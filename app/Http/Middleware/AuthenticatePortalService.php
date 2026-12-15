<?php

namespace App\Http\Middleware;

use App\Services\Portal\PortalUsers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Вызовы портала (Provisioning API): Authorization: Bearer <токен приложения>, сравнение hash_equals.
 * portal.service:billing — PORTAL_SERVICE_TOKEN, portal.service:partners — PORTAL_PARTNERS_SERVICE_TOKEN.
 * Пустой токен в .env — API приложения выключен. По желанию — allowlist IP (PORTAL_ALLOWED_IPS).
 */
class AuthenticatePortalService
{
    public function handle(Request $request, Closure $next, string $app = 'billing'): Response
    {
        $allowed = array_values(array_filter(array_map('trim', explode(',', (string) config('portal.allowed_ips')))));
        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            PortalUsers::audit('auth_failed', $app, null, null, ['reason' => 'ip', 'ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json(['error' => 'forbidden', 'message' => 'Доступ с этого адреса запрещён'], 403);
        }

        $expected = (string) config('portal.service_tokens.'.$app);
        $given = (string) $request->bearerToken();
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            PortalUsers::audit('auth_failed', $app, null, null, ['reason' => $expected === '' ? 'disabled' : 'token', 'ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json(['error' => 'unauthorized', 'message' => 'Нужен сервисный токен портала'], 401);
        }

        return $next($request);
    }
}
