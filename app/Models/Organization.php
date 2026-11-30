<?php

namespace App\Models;

use App\Models\Ai\AiBalance;
use App\Models\Ai\AiSubscription;
use App\Jobs\SendBillingNumberJob;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

class Organization extends Model
{
    use HasFactory;

    protected $fillable = ['name','INN','phone','email','address', 'client_id', 'has_access', 'business_type_id', 'reject_cause', 'balance', 'license_paid', 'sum_paid_for_license', 'order_number',
        'legal_name', 'legal_address', 'director', 'has_implementation', 'implementation_sum', 'ai_gift_promo_used'];

    protected $casts = [
        'balance' => 'decimal:4',
        'sum_paid_for_license' => 'decimal:4',
        'implementation_sum' => 'decimal:4',
        'has_implementation' => 'boolean',
        'ai_gift_promo_used' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::created(function (self $organization): void {
            if (!empty($organization->order_number)) {
                return;
            }

            // Новые организации получают номер из 14 цифр: unix-время + 4 случайные.
            // У старых остаётся 9-значный (id с нулями), по нему уже шли оплаты.
            $organization->forceFill([
                'order_number' => self::generateOrderNumber(),
            ])->saveQuietly();
        });

        // Первичное заполнение выше идёт через saveQuietly и сюда не попадает:
        // его отправляют после создания организации в CRM. Здесь только смена номера.
        static::updated(function (self $organization): void {
            if ($organization->wasChanged('order_number') && !empty($organization->order_number)) {
                SendBillingNumberJob::dispatch((int) $organization->id)->afterCommit();
            }
        });
    }

    public static function formatOrderNumber(int $number): string
    {
        return str_pad((string) $number, 9, '0', STR_PAD_LEFT);
    }

    /**
     * Номер организации нового формата: 10 цифр unix-времени + 4 случайные (14 знаков).
     * Проверяем занятость заранее; от гонки дополнительно страхует уникальный индекс.
     */
    public static function generateOrderNumber(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $number = now()->timestamp . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

            if (!static::query()->where('order_number', $number)->exists()) {
                return $number;
            }
        }

        throw new \RuntimeException('Organization: не удалось подобрать свободный order_number.');
    }

    /**
     * Допустимые форматы номера для оплаты: старый (9 цифр) и новый (14 цифр).
     */
    public static function isValidOrderNumber(string $value): bool
    {
        return (bool) preg_match('/^(\d{9}|\d{14})$/', $value);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function packs()
    {
        return $this->hasMany(OrganizationPack::class, 'organization_id');
    }

    public function businessType()
    {
        return $this->belongsTo(BusinessType::class);
    }

    public function history(): MorphMany
    {
        return $this->morphMany('App\Models\ModelHistory', 'model');
    }

    public function balances()
    {
        return $this->hasMany(ClientBalance::class, 'organization_id');
    }

    public function connections()
    {
        return $this->hasMany(OrganizationConnectionStatus::class, 'organization_id');
    }

    public function connectedServices()
    {
        return $this->hasMany(ConnectedClientServices::class, 'client_id', 'id');
    }

    public function latestConnection()
    {
        return $this->hasOne(OrganizationConnectionStatus::class, 'organization_id')->latestOfMany('status_date');
    }

    public function aiBalance()
    {
        return $this->hasOne(AiBalance::class, 'organization_id');
    }

    public function aiSubscriptions()
    {
        return $this->hasMany(AiSubscription::class, 'organization_id');
    }

    public function activeAiSubscription()
    {
        return $this->hasOne(AiSubscription::class, 'organization_id')->where('status', true)->latestOfMany('id');
    }

    public function getAppTariffAttribute()
    {
        $service = $this->connectedServices->first(function ($service) {
            return $service->tariff && $service->tariff->is_tariff;
        });

        return $service ? $service->tariff : null;
    }

    public function getTotalUserCountAttribute()
    {
        $count = 0;

        $mainTariff = $this->appTariff;
        if ($mainTariff) {
            $count += $mainTariff->user_count;
        }

        $extraUsers = $this->connectedServices->filter(function ($service) {
            return $service->tariff && $service->tariff->is_extra_user;
        });

        foreach ($extraUsers as $extra) {
            $count += ($extra->quantity ?? 1) * ($extra->tariff->user_count ?? 1);
        }

        return $count;
    }
}
