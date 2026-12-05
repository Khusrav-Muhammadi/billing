<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Приглашение друга. Бонус приглашающему начисляется после первой оплаты
 * подключения другом (см. App\Services\Referrals\ReferralService).
 */
class Referral extends Model
{
    public const STATUS_INVITED = 'invited';
    public const STATUS_FRIEND_PAID = 'friend_paid';
    public const STATUS_REWARDED = 'rewarded';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'inviter_client_id',
        'inviter_organization_id',
        'friend_name',
        'friend_email',
        'friend_phone',
        'friend_company',
        'comment',
        'status',
        'friend_client_id',
        'friend_commercial_offer_id',
        'friend_paid_at',
        'client_balance_id',
        'reward_sum',
        'reward_currency_id',
        'rewarded_at',
        'source',
        'reject_reason',
    ];

    protected $casts = [
        'inviter_client_id' => 'integer',
        'inviter_organization_id' => 'integer',
        'friend_client_id' => 'integer',
        'friend_commercial_offer_id' => 'integer',
        'client_balance_id' => 'integer',
        'reward_currency_id' => 'integer',
        'reward_sum' => 'decimal:4',
        'friend_paid_at' => 'datetime',
        'rewarded_at' => 'datetime',
    ];

    public static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    public function inviterClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'inviter_client_id');
    }

    public function inviterOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'inviter_organization_id');
    }

    public function friendClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'friend_client_id');
    }

    public function rewardCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'reward_currency_id');
    }
}
