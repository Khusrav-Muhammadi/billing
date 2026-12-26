<?php

namespace App\Models\Ai;

use App\Models\Currency;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class AiBalance extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'currency_id',
        'limited_balance',
        'ai_balance',
        'is_agent_enabled',
        'scheduled_activation_at',
    ];

    protected $casts = [
        'limited_balance' => 'decimal:4',
        'ai_balance' => 'decimal:4',
        'is_agent_enabled' => 'boolean',
        'scheduled_activation_at' => 'date',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function totalBalance(): float
    {
        return (float) $this->limited_balance + (float) $this->ai_balance;
    }

    /**
     * Money in ai_balance reserved for future prepaid months
     * (from next calendar month through subscription expires_at).
     * Must NOT be spent on mid-month token overage.
     */
    public function reservedWalletAmount(): float
    {
        $cursor = Carbon::now('Asia/Dushanbe')->addMonthNoOverflow()->startOfMonth();
        $subscriptions = AiSubscription::paidFrom((int) $this->organization_id, $cursor);
        $reserved = 0.0;

        // Каждое 1-е число покупается лимит чата и лимит анализа звонков, поэтому держим деньги на оба.
        for ($months = 0; $months < 120; $months++) {
            $inEffect = AiSubscription::latestPerCategory($subscriptions->filter(
                fn (AiSubscription $row): bool => $row->started_at <= $cursor && $row->expires_at >= $cursor
            ));
            if ($inEffect->isEmpty() && $subscriptions->every(fn (AiSubscription $row): bool => $row->expires_at < $cursor)) {
                break;
            }
            // Прайс строго в валюте баланса — без FX / fallback.
            $reserved += $inEffect->sum(fn (AiSubscription $row): float => $row->plan->monthlyLimitForCurrency((int) $this->currency_id));
            $cursor->addMonthNoOverflow();
        }

        return round($reserved, 4);
    }

    /**
     * Free part of ai_balance (top-ups / leftovers) that may be used
     * when limited_balance is exhausted during the month.
     */
    public function spendableWalletAmount(): float
    {
        $reserved = $this->reservedWalletAmount();

        return round(max(0.0, (float) $this->ai_balance - $reserved), 4);
    }

    /**
     * How much can still pay for tokens right now:
     * positive limited + spendable wallet (not reserved months).
     */
    public function availableForUsageAmount(): float
    {
        $limited = max(0.0, (float) $this->limited_balance);
        $spendable = $this->spendableWalletAmount();

        return round($limited + $spendable, 4);
    }
}
