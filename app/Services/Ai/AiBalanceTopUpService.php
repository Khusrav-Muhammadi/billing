<?php

namespace App\Services\Ai;

use App\Jobs\Ai\AiAgentToggleJob;
use App\Models\Ai\AiBalance;
use App\Models\Ai\AiBalanceTransaction;
use App\Models\CommercialOffer;
use App\Services\Currency\CurrencyConverter;
use App\Support\CurrencyResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Top-up of free ai_balance (wallet), not limited_balance.
 * Reserved prepaid months are unaffected — top-up increases spendable portion.
 */
class AiBalanceTopUpService
{
    public function __construct(private readonly CurrencyConverter $converter)
    {
    }

    /**
     * Зачисление оплаченного КП «Пополнение ИИ-счёта». На счёт идёт сумма в валюте счёта (grand_total),
     * а не долларовая сумма списания с карты (payable_total).
     */
    public function topUpFromOffer(CommercialOffer $offer): void
    {
        $amount = (float) ($offer->grand_total ?: $offer->payable_total ?: 0);
        if ($amount <= 0) {
            return;
        }

        $offerCurrency = CurrencyConverter::code($offer->currency);
        $balanceCurrency = CurrencyConverter::code(
            AiBalance::query()->with('currency:id,symbol_code')->where('organization_id', (int) $offer->organization_id)->first()?->currency?->symbol_code
        );
        if ($balanceCurrency !== '' && $offerCurrency !== '' && $balanceCurrency !== $offerCurrency) {
            $amount = round($amount * $this->converter->requireRate($offerCurrency, $balanceCurrency), 4);
        }

        // Первое пополнение: ИИ у клиента ещё не было, счёт открываем в валюте оплаты.
        AiBalance::query()->firstOrCreate(
            ['organization_id' => (int) $offer->organization_id],
            ['currency_id' => CurrencyResolver::idFromCode($offerCurrency), 'limited_balance' => 0, 'ai_balance' => 0, 'is_agent_enabled' => false]
        );

        $this->topUp(
            (int) $offer->organization_id,
            $amount,
            sprintf('Пополнение ИИ-счёта, платёж КП #%d', $offer->id)
        );
    }

    public function topUp(int $organizationId, float $amount, ?string $description = null): AiBalance
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Top-up amount must be positive.');
        }

        return DB::transaction(function () use ($organizationId, $amount, $description): AiBalance {
            /** @var AiBalance $balance */
            $balance = AiBalance::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->firstOrFail();

            $balance->ai_balance = round((float) $balance->ai_balance + $amount, 4);
            $balance->save();

            AiBalanceTransaction::query()->create([
                'organization_id' => $balance->organization_id,
                'currency_id' => $balance->currency_id,
                'type' => AiBalanceTransaction::TYPE_TOPUP,
                'target_balance' => AiBalanceTransaction::TARGET_AI_BALANCE,
                'amount' => $amount,
                'description' => $description ?: 'Пополнение ИИ-баланса',
            ]);

            // If agent was off only due to empty spendable/limited — billing cycle
            // or explicit check can re-enable. Re-enable immediately if usable funds exist.
            if (! $balance->is_agent_enabled && $balance->availableForUsageAmount() > 0) {
                $balance->is_agent_enabled = true;
                $balance->scheduled_activation_at = null;
                $balance->save();
                DB::afterCommit(fn () => AiAgentToggleJob::deliver(organizationId: (int) $balance->organization_id, enabled: true));
            }

            Log::info('AiBalanceTopUpService: topped up', [
                'organization_id' => $organizationId,
                'amount' => $amount,
                'ai_balance' => $balance->ai_balance,
                'spendable' => $balance->spendableWalletAmount(),
                'reserved' => $balance->reservedWalletAmount(),
            ]);

            return $balance->fresh();
        });
    }
}
