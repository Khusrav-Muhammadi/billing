<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Services\Portal\OidcClient;
use App\Services\Portal\OidcException;
use App\Services\Portal\PortalSessions;
use App\Services\Portal\PortalUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Вход в админку биллинга через портал (OIDC Authorization Code + PKCE, max_age=3600) и back-channel logout.
 *
 * Пользователь находится только по users.portal_uuid = sub (его привязывает provisioning портала),
 * только сотрудник (role = admin) с выданным доступом (portal_billing_active = true).
 * Вход паролем (AuthenticatedSessionController) работает как раньше.
 */
class PortalSsoController extends Controller
{
    private const SESSION_KEY = 'portal.oidc';

    /** Сколько живёт начатый вход (state, nonce, code_verifier), секунд */
    private const REQUEST_TTL = 600;

    public function redirect(Request $request, OidcClient $oidc): RedirectResponse
    {
        abort_unless(OidcClient::enabled(), 404);

        $req = OidcClient::newRequest();
        try {
            $url = $oidc->authorizationUrl($req['state'], $req['nonce'], $req['challenge']);
        } catch (Throwable $e) {
            report($e);

            return $this->fail('Портал сейчас недоступен. Попробуйте позже или войдите по логину и паролю.');
        }

        $request->session()->put(self::SESSION_KEY, [
            'state' => $req['state'],
            'nonce' => $req['nonce'],
            'verifier' => $req['verifier'],
            'at' => time(),
        ]);

        return redirect()->away($url);
    }

    public function callback(Request $request, OidcClient $oidc): RedirectResponse
    {
        abort_unless(OidcClient::enabled(), 404);

        // Одноразово: повтор того же callback (назад в браузере, подделка) не пройдёт.
        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');
        $code = $request->query('code');

        if (! is_array($pending) || ! is_string($state) || ! is_string($pending['state'] ?? null) || ! hash_equals($pending['state'], $state)) {
            PortalUsers::audit('login_failed', 'billing', null, null, ['reason' => 'state', 'ip' => $request->ip()]);

            return $this->fail('Вход через портал не удался: начните вход заново.');
        }
        if (time() - (int) ($pending['at'] ?? 0) > self::REQUEST_TTL) {
            return $this->fail('Вход через портал занял слишком много времени: начните заново.');
        }

        $error = $request->query('error');
        if (is_string($error) && $error !== '') {
            PortalUsers::audit('login_failed', 'billing', null, null, ['reason' => Str::limit($error, 64, ''), 'ip' => $request->ip()]);

            return $this->fail($error === 'access_denied'
                ? 'В портале нет доступа к биллингу. Запросите его в разделе «Мои приложения».'
                : 'Портал отклонил вход. Попробуйте ещё раз.');
        }
        if (! is_string($code) || $code === '' || strlen($code) > 4096) {
            return $this->fail('Вход через портал не удался: начните вход заново.');
        }

        try {
            $claims = $oidc->exchangeCode($code, (string) $pending['verifier'], (string) $pending['nonce']);
        } catch (OidcException $e) {
            PortalUsers::audit('login_failed', 'billing', null, null, ['reason' => Str::limit($e->getMessage(), 200, ''), 'ip' => $request->ip()]);

            return $this->fail('Вход через портал не удался. Попробуйте ещё раз.');
        } catch (Throwable $e) {
            report($e);

            return $this->fail('Портал сейчас недоступен. Попробуйте позже или войдите по логину и паролю.');
        }

        $sub = (string) $claims['sub'];
        $sid = is_string($claims['sid'] ?? null) ? $claims['sid'] : null;
        $user = User::query()->where('portal_uuid', $sub)->first();
        if ($user === null || ! PortalUsers::isStaff($user) || $user->portal_billing_active !== true) {
            PortalUsers::audit('login_failed', 'billing', $user, null, [
                'reason' => $user === null ? 'unknown_sub' : (PortalUsers::isStaff($user) ? 'inactive' : 'not_staff'),
                'sub' => $sub,
                'ip' => $request->ip(),
            ]);

            return $this->fail('Учётная запись в биллинге не найдена или доступ отозван. Обратитесь к администратору портала.');
        }

        Auth::guard('web')->login($user);
        // Новый id сессии, как при входе паролем
        $request->session()->regenerate();
        $row = PortalSessions::record($user, $sub, $sid, $request->session()->getId());
        $request->session()->put(PortalSessions::SESSION_KEY, $row->id);

        PortalUsers::audit('login', 'billing', $user, null, ['sid' => $sid, 'ip' => $request->ip()]);

        return redirect()->intended(RouteServiceProvider::HOME);
    }

    /**
     * OpenID Connect Back-Channel Logout: портал закрывает сессии сотрудника (выход, отзыв доступа, блокировка).
     */
    public function backchannelLogout(Request $request, OidcClient $oidc): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        if (! OidcClient::enabled()) {
            return response()->json(['error' => 'not_configured', 'message' => 'Вход через портал не настроен'], 404, $headers);
        }

        $token = $request->input('logout_token');
        if (! is_string($token) || $token === '' || strlen($token) > 16384) {
            return response()->json(['error' => 'invalid_request', 'message' => 'Нет logout_token'], 400, $headers);
        }

        try {
            $claims = $oidc->verifyLogoutToken($token);
        } catch (OidcException $e) {
            PortalUsers::audit('backchannel_rejected', 'billing', null, null, ['reason' => Str::limit($e->getMessage(), 200, '')]);

            return response()->json(['error' => 'invalid_request', 'message' => 'logout_token не прошёл проверку'], 400, $headers);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'temporarily_unavailable', 'message' => 'Не удалось проверить logout_token'], 503, $headers);
        }

        $closed = PortalSessions::revoke($claims['sub'], $claims['sid']);
        PortalUsers::audit('backchannel_logout', 'billing', null, null, ['sub' => $claims['sub'], 'sid' => $claims['sid'], 'sessions_closed' => $closed]);

        return response()->json(['ok' => true], 200, $headers);
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect('/login')->with('error', $message);
    }
}
