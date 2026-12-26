<?php

namespace App\Services\Ai;

use App\Jobs\Ai\AiAgentToggleJob;
use App\Models\Ai\AiBalance;
use App\Models\Ai\AiBalanceTransaction;
use App\Models\Ai\AiSubscription;
use App\Models\Ai\AiTariffPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AiMonthlyService
{
    /**
     * Run at the very end of the month (23:59, Asia/Dushanbe).
     * Burns remaining limited_balance into company profit.
     */
    public function processEndOfMonth(): void
    {
        $now = Carbon::now('Asia/Dushanbe');

        if (! $now->isLastOfMonth()) {
            Log::info('AiMonthlyService::processEndOfMonth called on non-last day, skipping.');
            return;
        }

        AiBalance::query()
            ->where('limited_balance', '>', 0)
            ->each(function (AiBalance $balance): void {
                DB::transaction(function () use ($balance): void {
                    $balance = AiBalance::query()
                        ->where('id', $balance->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $balance || (float) $balance->limited_balance <= 0) {
                        return;
                    }

                    $activeDemo = AiSubscription::query()
                        ->where('organization_id', $balance->organization_id)
                        ->active()
                        ->where('period_months', 0)
                        ->where('expires_at', '>', now())
                        ->exists();
                    if ($activeDemo) {
                        return;
                    }

                    $expired = (float) $balance->limited_balance;
                    $balance->limited_balance = 0;
                    // После сгорания лимита агент должен быть выключен до покупки нового месяца.
                    $wasEnabled = (bool) $balance->is_agent_enabled;
                    $balance->is_agent_enabled = false;
                    $balance->save();

                    AiBalanceTransaction::query()->create([
                        'organization_id' => $balance->organization_id,
                        'currency_id' => $balance->currency_id,
                        'type' => AiBalanceTransaction::TYPE_EXPIRED_PROFIT,
                        'target_balance' => AiBalanceTransaction::TARGET_LIMITED,
                        'amount' => $expired,
                        'description' => 'Сгорание лимитированного остатка в конце месяца',
                    ]);

                    if ($wasEnabled) {
                        DB::afterCommit(fn () => AiAgentToggleJob::deliver(organizationId: (int) $balance->organization_id, enabled: false));
                    }

                    Log::info('AiMonthlyService: limited balance expired', [
                        'organization_id' => $balance->organization_id,
                        'amount' => $expired,
                    ]);
                });
            });
    }

    /**
     * Run at the beginning of the month (00:01, Asia/Dushanbe).
     * Covers any debt from ai_balance, then grants monthly limit.
     */
    public function processStartOfMonth(): void
    {
        $now = Carbon::now('Asia/Dushanbe');

        if ($now->day !== 1) {
            Log::info('AiMonthlyService::processStartOfMonth called on non-first day, skipping.');
            return;
        }

        AiBalance::query()
            ->with(['organization'])
            ->each(function (AiBalance $balance): void {
                try {
                    DB::transaction(function () use ($balance): void {
                        $balance = AiBalance::query()
                            ->where('id', $balance->id)
                            ->lockForUpdate()
                            ->first();

                        if (! $balance) {
                            return;
                        }

                        $this->coverDebt($balance);
                        $this->grantStartOfMonthLimits($balance);
                    });
                } catch (\Throwable $e) {
                    // Не продолжаем с нулём/фолбеком — фиксируем ошибку и идём к следующей org.
                    Log::error('AiMonthlyService: start of month failed', [
                        'organization_id' => $balance->organization_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }

    /** 1-го числа покупаем из кошелька лимит каждой действующей подписки: чата и анализа звонков. */
    private function grantStartOfMonthLimits(AiBalance $balance): void
    {
        $now = Carbon::now('Asia/Dushanbe');
        $subscriptions = AiSubscription::paidAt((int) $balance->organization_id, $now);
        if ($subscriptions->isEmpty()) {
            return;
        }

        // Повторный запуск в тот же день не должен купить месяц второй раз.
        $alreadyGranted = AiBalanceTransaction::query()
            ->where('organization_id', $balance->organization_id)
            ->where('type', AiBalanceTransaction::TYPE_TARIFF_GRANT)
            ->where('created_at', '>=', $now->copy()->startOfMonth())
            ->exists();
        if ($alreadyGranted) {
            return;
        }

        $wasEnabled = (bool) $balance->is_agent_enabled;
        foreach ($subscriptions as $subscription) {
            $this->purchaseMonth($balance, $subscription->plan);
        }

        $balance->is_agent_enabled = $balance->availableForUsageAmount() > 0;
        $balance->save();
        if ($balance->is_agent_enabled) {
            $balance->scheduled_activation_at = null;
            $balance->save();
        } else {
            app(AiScheduledActivationService::class)->recalculate($balance);
        }

        if ($wasEnabled !== (bool) $balance->is_agent_enabled) {
            $enabled = (bool) $balance->is_agent_enabled;
            DB::afterCommit(fn () => AiAgentToggleJob::deliver(organizationId: (int) $balance->organization_id, enabled: $enabled));
        }
    }

    private function purchaseMonth(AiBalance $balance, AiTariffPlan $plan): void
    {
        $cost = $plan->monthlyLimitForCurrency((int) $balance->currency_id);
        if ((float) $balance->ai_balance < $cost) {
            Log::warning('AiMonthlyService: ai_balance insufficient for monthly purchase', [
                'organization_id' => $balance->organization_id,
                'plan_id' => $plan->id,
                'ai_balance' => $balance->ai_balance,
                'required' => $cost,
            ]);

            return;
        }

        $balance->ai_balance = round((float) $balance->ai_balance - $cost, 4);
        $balance->save();

        AiBalanceTransaction::query()->create([
            'organization_id' => $balance->organization_id,
            'currency_id' => $balance->currency_id,
            'type' => AiBalanceTransaction::TYPE_MONTHLY_PURCHASE,
            'target_balance' => AiBalanceTransaction::TARGET_AI_BALANCE,
            'amount' => $cost,
            'description' => "Покупка месячного лимита из кошелька ИИ ({$plan->name})",
        ]);

        $this->grantMonthlyLimit($balance, $plan, false);
    }

    public function grantMonthlyLimit(AiBalance $balance, AiTariffPlan $plan, bool $prorated): void
    {
        $fullCost = $plan->monthlyLimitForCurrency((int) $balance->currency_id);

        if ($prorated) {
            $now = Carbon::now('Asia/Dushanbe');
            $daysInMonth = (int) $now->daysInMonth;
            $dayOfMonth = (int) $now->day;
            $daysLeft = $daysInMonth - $dayOfMonth + 1;
            $grantAmount = round(($fullCost / $daysInMonth) * $daysLeft, 4);
            $type = AiBalanceTransaction::TYPE_TARIFF_GRANT_PRORATED;
            $description = "Пропорциональное начисление лимита: {$daysLeft}/{$daysInMonth} дней";
        } else {
            $grantAmount = $fullCost;
            $type = AiBalanceTransaction::TYPE_TARIFF_GRANT;
            $description = "Ежемесячное начисление лимита по тарифу «{$plan->name}»";
        }

        $balance->increment('limited_balance', $grantAmount);

        AiBalanceTransaction::query()->create([
            'organization_id' => $balance->organization_id,
            'currency_id' => $balance->currency_id,
            'type' => $type,
            'target_balance' => AiBalanceTransaction::TARGET_LIMITED,
            'amount' => $grantAmount,
            'description' => $description,
        ]);

        Log::info('AiMonthlyService: granted monthly limit', [
            'organization_id' => $balance->organization_id,
            'amount' => $grantAmount,
            'prorated' => $prorated,
        ]);
    }

    private function coverDebt(AiBalance $balance): void
    {
        $limited = (float) $balance->limited_balance;

        if ($limited >= 0) {
            return;
        }

        $debt = abs($limited);
        // Погашаем долг только из свободной части кошелька — резерв месяцев не трогаем.
        $spendable = $balance->spendableWalletAmount();
        if ($spendable <= 0) {
            return;
        }

        $covered = min($debt, $spendable);
        $balance->ai_balance = round((float) $balance->ai_balance - $covered, 4);
        $balance->limited_balance = round($limited + $covered, 4);
        $balance->save();

        AiBalanceTransaction::query()->create([
            'organization_id' => $balance->organization_id,
            'currency_id' => $balance->currency_id,
            'type' => AiBalanceTransaction::TYPE_DEBT_COVER,
            'target_balance' => AiBalanceTransaction::TARGET_AI_BALANCE,
            'amount' => $covered,
            'description' => 'Погашение долга лимитированного баланса из свободного ИИ-счёта',
        ]);
    }
}
