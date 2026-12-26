<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommercialOffer extends Model
{
    use HasFactory;

    /** Ключ в snapshot: скидка клиенту, см. clientDiscount(). */
    public const CLIENT_DISCOUNT_KEY = 'client_discount';

    protected $fillable = [
        'organization_id',
        'partner_id',
        'tariff_id',
        'payment_id',
        'created_by',
        'status',
        'request_type',
        'saved_at',
        'locked_at',
        'status_date',
        'pricing_date',
        'currency',
        'payable_currency',
        'card_payment_type',
        'period_months',
        'extra_users',
        'client_name',
        'client_phone',
        'client_email',
        'partner_name',
        'partner_phone',
        'partner_email',
        'payer_type',
        'manager_name',
        'original_total',
        'monthly_total',
        'period_total',
        'grand_total',
        'payable_total',
        'conversion_rate',
        'payment_link',
    ];

    protected $casts = [
        'saved_at' => 'datetime',
        'locked_at' => 'datetime',
        'status_date' => 'date',
        'pricing_date' => 'date',
        'original_total' => 'decimal:4',
        'monthly_total' => 'decimal:4',
        'period_total' => 'decimal:4',
        'grand_total' => 'decimal:4',
        'payable_total' => 'decimal:4',
        'conversion_rate' => 'decimal:12',
        'selected_services' => 'array',
        'allowed_payment_methods' => 'array',
        'snapshot' => 'array',
    ];

    public function items()
    {
        return $this->hasMany(CommercialOfferItem::class);
    }

    public function services()
    {
        return $this->items();
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function partner()
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function tariff()
    {
        return $this->belongsTo(Tariff::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function offerStatuses()
    {
        return $this->hasMany(CommercialOfferStatus::class)->orderByDesc('status_date')->orderByDesc('id');
    }

    public function latestOfferStatus()
    {
        return $this->hasOne(CommercialOfferStatus::class)->latestOfMany('id');
    }

    public function aiItem()
    {
        return $this->hasOne(\App\Models\Ai\CommercialOfferAiItem::class);
    }

    public function aiItems()
    {
        return $this->hasMany(\App\Models\Ai\CommercialOfferAiItem::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Оплата уже проведена (карточка или история статусов): второй раз проводить нельзя. */
    public function hasPaidStatus(): bool
    {
        return (string) $this->status === 'paid' || $this->offerStatuses()->where('status', 'paid')->exists();
    }

    /**
     * Скидка клиенту, учтённая в сумме к оплате (документы раздела «Скидки клиентам»). null — скидки нет.
     * Цена КП (grand_total, позиции) остаётся прежней. Пишет только ClientDiscountService.
     *
     * amount — скидка в валюте КП, base — сумма, с которой она считалась, factor — какая доля base осталась к оплате,
     * payable_before — сумма к оплате до скидки и до пересчёта под карту, payable — после скидки в той же валюте.
     *
     * @return array{amount: float, currency: string, base: float, factor: float, payable: float, payable_before: array{currency: string, total: float, conversion_rate: ?float}}|null
     */
    public function clientDiscount(): ?array
    {
        $saved = is_array($this->snapshot) ? ($this->snapshot[self::CLIENT_DISCOUNT_KEY] ?? null) : null;
        if (!is_array($saved) || !is_array($saved['payable_before'] ?? null)) {
            return null;
        }
        $amount = (float) $saved['amount'];
        $base = (float) $saved['base'];
        $before = $saved['payable_before'];

        return [
            'amount' => $amount,
            'currency' => (string) $saved['currency'],
            'base' => $base,
            'factor' => $base > 0 ? max(0.0, 1 - $amount / $base) : 1.0,
            'payable' => (float) $saved['payable'],
            'payable_before' => [
                'currency' => (string) $before['currency'],
                'total' => (float) $before['total'],
                'conversion_rate' => ($before['conversion_rate'] ?? null) !== null ? (float) $before['conversion_rate'] : null,
            ],
        ];
    }

    /**
     * Подключение считается оплаченным, если оплата есть в карточке,
     * в истории статусов или у связанного платежа.
     * Такой КП из таблицы удалять нельзя.
     */
    public function isPaid(): bool
    {
        if ((string) $this->status === 'paid') {
            return true;
        }

        $statuses = $this->relationLoaded('offerStatuses')
            ? $this->offerStatuses
            : $this->offerStatuses()->get(['id', 'status']);

        if ($statuses->contains(fn ($row) => (string) $row->status === 'paid')) {
            return true;
        }

        if ($this->relationLoaded('payment')) {
            return $this->payment?->paid_at !== null;
        }

        return $this->payment()->whereNotNull('paid_at')->exists();
    }
}
