<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'login',
        'phone',
        'address',
        'role',
        'status',
        'partner_status_id',
        'partner_id',
        'country_id',
        'payment_methods',
        'account_id',
        'currency_id',
        'sham_link',
        'has_implementation',
        'implementation_required',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Портал сотрудников: в ответы API (/api/login, списки) не отдаём.
        'portal_uuid',
        'portal_billing_active',
        'portal_partners_active',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'payment_methods' => 'array',
        'currency_id' => 'integer',
        'has_implementation' => 'boolean',
        'implementation_required' => 'boolean',
        'portal_billing_active' => 'boolean',
        'portal_partners_active' => 'boolean',
    ];

    public function partnerStatus()
    {
        return $this->belongsTo(PartnerStatus::class, 'partner_status_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    public function history(): MorphMany
    {
        return $this->morphMany(ModelHistory::class, 'model');
    }

    public function procents(): HasMany
    {
        return $this->hasMany(PartnerProcent::class, 'partner_id');
    }
}
