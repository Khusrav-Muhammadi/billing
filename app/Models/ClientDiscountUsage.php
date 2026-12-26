<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Скидка по одному документу в одном КП: зарезервирована, списана или возвращена. */
class ClientDiscountUsage extends Model
{
    public const RESERVED = 'reserved';
    public const USED = 'used';
    public const RELEASED = 'released';

    protected $fillable = [
        'client_discount_id',
        'organization_id',
        'commercial_offer_id',
        'status',
        'amount',
        'currency_id',
        'offer_amount',
        'offer_currency_id',
        'is_replaceable',
        'held_until',
        'used_at',
        'released_at',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'offer_amount' => 'decimal:4',
        'is_replaceable' => 'boolean',
        'held_until' => 'datetime',
        'used_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function discount(): BelongsTo
    {
        return $this->belongsTo(ClientDiscount::class, 'client_discount_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(CommercialOffer::class, 'commercial_offer_id');
    }

    /** Занимает скидку: ждёт оплаты или уже оплачена. */
    public function isActive(): bool
    {
        return in_array($this->status, [self::RESERVED, self::USED], true);
    }

    /** Неоплаченная оплата из CRM, которую можно заменить новой. */
    public function canBeReplaced(): bool
    {
        return $this->status === self::RESERVED && $this->is_replaceable;
    }

    public function isHeld(): bool
    {
        return $this->held_until !== null && $this->held_until->isFuture();
    }
}
