<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Одна ссылка на оплату у провайдера. У платежа их может быть несколько. */
class PaymentCheckoutAttempt extends Model
{
    public const PROVIDER_OCTO = 'octo';

    /** По такой ссылке уже не заплатить: нужна новая. */
    private const CLOSED_STATUSES = ['canceled', 'cancelled', 'failed', 'rejected', 'expired'];

    protected $fillable = [
        'payment_id',
        'provider',
        'shop_transaction_id',
        'provider_payment_id',
        'url',
        'amount',
        'currency',
        'status',
        'expires_at',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'expires_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public static function isClosedStatus(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), self::CLOSED_STATUSES, true);
    }
}
