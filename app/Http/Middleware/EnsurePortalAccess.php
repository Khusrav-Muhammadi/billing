<?php

namespace App\Http\Middleware;

use App\Models\PortalSession;
use App\Models\User;
use App\Services\Portal\PortalSessions;
use App\Services\Portal\PortalUsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Сессия админки закрывается, если:
 *  - портал отозвал доступ к биллингу (users.portal_billing_active = false) — и для входа паролем;
 *  - сессия открыта через портал, а портал её закрыл (back-channel logout) — по строке portal_sessions,
 *    не по id сессии: id мог смениться, отзыв должен сработать всё равно.
 */
class EnsurePortalAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Auth::guard('web')->check()) {
            return $next($request);
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $reason = null;
        if ($user->portal_billing_active === false) {
            $reason = 'access_revoked';
        } else {
            $id = $request->session()->get(PortalSessions::SESSION_KEY);
            if ($id !== null) {
                $row = is_int($id) ? PortalSession::query()->whereKey($id)->first() : null;
                if ($row === null || $row->revoked_at !== null || (int) $row->user_id !== (int) $user->id) {
                    $reason = 'portal_logout';
                }
            }
        }
        if ($reason === null) {
            return $next($request);
        }

        PortalUsers::audit('session_closed', 'billing', $user, null, ['reason' => $reason]);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Сессия завершена порталом — войдите снова', 'code' => $reason], 401);
        }

        return redirect('/login')->with('error', $reason === 'access_revoked'
            ? 'Доступ к биллингу отозван в портале сотрудников.'
            : 'Сессия завершена в портале. Войдите снова.');
    }
}
