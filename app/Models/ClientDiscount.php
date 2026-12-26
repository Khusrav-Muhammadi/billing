<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Документ «Скидка клиенту». Суммы и вид после создания не меняются. */
class ClientDiscount extends Model
{
    public const TYPE_AMOUNT = 'amount';
    public const TYPE_PERCENT = 'percent';

    protected $fillable = [
        'organization_id',
        'type',
        'amount',
        'currency_id',
        'percent',
        'is_reusable',
        'starts_on',
        'expires_on',
        'comment',
        'author_id',
        'canceled_at',
        'canceled_by',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'percent' => 'decimal:4',
        'is_reusable' => 'boolean',
        'starts_on' => 'date:Y-m-d',
        'expires_on' => 'date:Y-m-d',
        'canceled_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function canceledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'canceled_by');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(ClientDiscountUsage::class);
    }

    /** Документы, по которым сегодня можно дать скидку (без учёта остатка). */
    public function scopeEffective(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query->whereNull('canceled_at')
            ->whereDate('starts_on', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', $today));
    }

    public function isEffective(): bool
    {
        $today = now()->toDateString();

        return $this->canceled_at === null
            && $this->starts_on->toDateString() <= $today
            && ($this->expires_on === null || $this->expires_on->toDateString() >= $today);
    }

    /** Статус для списка: canceled, used, reserved (ждёт оплаты), expired, scheduled (ещё не началась), active. */
    public function statusCode(): string
    {
        return match (true) {
            $this->canceled_at !== null => 'canceled',
            !$this->hasRemainder($this->usages) => $this->usages->contains('status', ClientDiscountUsage::RESERVED) ? 'reserved' : 'used',
            $this->isEffective() => 'active',
            $this->starts_on->isFuture() => 'scheduled',
            default => 'expired',
        };
    }

    public function isPercent(): bool
    {
        return $this->type === self::TYPE_PERCENT;
    }

    /**
     * Сколько виртуальных денег свободно при этих списаниях.
     *
     * @param  iterable<ClientDiscountUsage>  $usages  списания этого документа
     */
    public function remainingAmount(iterable $usages): float
    {
        $spent = 0.0;
        foreach ($usages as $usage) {
            $spent += $usage->isActive() ? (float) $usage->amount : 0.0;
        }

        return max(0.0, round((float) $this->amount - $spent, 4));
    }

    /**
     * Есть ли что дать по документу: остаток денег или неиспользованный процент.
     *
     * @param  iterable<ClientDiscountUsage>  $usages  списания этого документа
     */
    public function hasRemainder(iterable $usages): bool
    {
        if (!$this->isPercent()) {
            return $this->remainingAmount($usages) > 0;
        }
        if ($this->is_reusable) {
            return true;
        }
        foreach ($usages as $usage) {
            if ($usage->isActive()) {
                return false;
            }
        }

        return true;
    }
}
