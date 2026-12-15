<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Сессия админки, открытая входом через портал: sid из id_token → id сессии Laravel.
 * revoked_at — портал закрыл сессию (back-channel logout) или отозвал доступ (provisioning).
 *
 * @property int $id
 * @property int $user_id
 * @property string $sub
 * @property string|null $sid
 * @property string $session_id
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
class PortalSession extends Model
{
    protected $fillable = ['user_id', 'sub', 'sid', 'session_id'];

    protected $casts = ['revoked_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
