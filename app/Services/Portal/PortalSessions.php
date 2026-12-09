<?php

namespace App\Services\Portal;

use App\Models\PortalSession;
use App\Models\User;
use Illuminate\Support\Str;
use Throwable;

/**
 * Сессии админки, открытые через портал, и принудительное завершение.
 *
 * Сессия закрывается двумя способами сразу:
 *  1) файл/запись сессии удаляется из хранилища по сохранённому id;
 *  2) строка portal_sessions помечается revoked_at — EnsurePortalAccess выкинет пользователя,
 *     даже если id сессии успел смениться.
 * Сессии входа по паролю закрывает portal_billing_active=false (EnsurePortalAccess) на следующем запросе.
 */
final class PortalSessions
{
    public const SESSION_KEY = 'portal.session';

    public static function record(User $user, string $sub, ?string $sid, string $sessionId): PortalSession
    {
        return PortalSession::query()->create([
            'user_id' => $user->id,
            'sub' => $sub,
            'sid' => $sid,
            'session_id' => $sessionId,
        ]);
    }

    /**
     * Back-channel logout: по sid (и sub, если пришёл) или по sub — все сессии сотрудника.
     */
    public static function revoke(?string $sub, ?string $sid): int
    {
        $query = PortalSession::query()->whereNull('revoked_at');
        if ($sid !== null) {
            $query->where('sid', $sid);
            if ($sub !== null) {
                $query->where('sub', $sub);
            }
        } elseif ($sub !== null) {
            $query->where('sub', $sub);
        } else {
            return 0;
        }

        return self::close($query->get()->all());
    }

    /**
     * Отзыв доступа к биллингу: все сессии через портал + «запомнить меня».
     */
    public static function revokeUser(User $user): int
    {
        $count = self::close(PortalSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->get()->all());

        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        return $count;
    }

    /**
     * @param  array<int, PortalSession>  $sessions
     */
    private static function close(array $sessions): int
    {
        $handler = session()->driver()->getHandler();
        foreach ($sessions as $s) {
            try {
                $handler->destroy($s->session_id);
            } catch (Throwable $e) {
                report($e);
            }
            $s->forceFill(['revoked_at' => now()])->save();
        }

        return count($sessions);
    }
}
