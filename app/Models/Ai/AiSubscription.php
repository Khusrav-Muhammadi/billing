<?php

namespace App\Models\Ai;

use App\Models\CommercialOffer;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AiSubscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'plan_id',
        'status',
        'period_months',
        'price_paid',
        'started_at',
        'expires_at',
        'last_crm_fetch_at',
        'commercial_offer_id',
    ];

    protected $casts = [
        'status' => 'boolean',
        'price_paid' => 'decimal:4',
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'last_crm_fetch_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AiTariffPlan::class, 'plan_id');
    }

    public function commercialOffer(): BelongsTo
    {
        return $this->belongsTo(CommercialOffer::class);
    }

    public function aiBalance(): HasOne
    {
        return $this->hasOne(AiBalance::class, 'organization_id', 'organization_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    /**
     * Оплаченные подписки, действующие в этот момент: по одной (последней) на чат и на анализ звонков.
     * Демо не входит: месячный лимит ему не покупают.
     *
     * @return Collection<int, AiSubscription>
     */
    public static function paidAt(int $organizationId, Carbon $at): Collection
    {
        return self::latestPerCategory(self::paid($organizationId, $at)->where('started_at', '<=', $at)->get());
    }

    /** @return Collection<int, AiSubscription> оплаченные подписки, которые ещё не закончились (в том числе будущие) */
    public static function paidFrom(int $organizationId, Carbon $at): Collection
    {
        return self::paid($organizationId, $at)->get();
    }

    /** @param  Collection<int, AiSubscription>  $subscriptions  отсортированы от новых к старым */
    public static function latestPerCategory(Collection $subscriptions): Collection
    {
        return $subscriptions
            ->unique(fn (AiSubscription $row): string => AiTariffPlan::normalizeCategory((string) ($row->plan?->category ?? '')))
            ->values();
    }

    private static function paid(int $organizationId, Carbon $at)
    {
        return self::query()
            ->where('organization_id', $organizationId)
            ->active()
            ->where('period_months', '>', 0)
            ->where('expires_at', '>=', $at)
            ->whereHas('plan')
            ->with('plan.currentPrice')
            ->orderByDesc('id');
    }
}
