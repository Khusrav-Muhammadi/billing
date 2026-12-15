<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Portal\OidcClient;
use App\Services\Portal\OidcException;
use App\Services\Portal\PortalUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Вход в кабинет партнёров через портал: кабинет (X-Partners-Token) присылает id_token, который он получил
 * от портала и уже проверил. Биллинг не верит кабинету на слово: сам проверяет подпись по JWKS портала, iss,
 * aud = client_id кабинета, срок, nonce; один id_token — один вход. Сотрудник ищется только по portal_uuid = sub,
 * роль admin и выданный порталом доступ к кабинету (portal_partners_active = true).
 * Ответ — как у /api/login: {token, user}. Токен назван portal-partners.
 */
class PartnersSsoController extends Controller
{
    public const TOKEN_NAME = 'portal-partners';

    public function store(Request $request, OidcClient $oidc): JsonResponse
    {
        if (! OidcClient::partnersEnabled()) {
            return response()->json(['error' => 'not_configured', 'message' => 'Вход в кабинет через портал не настроен'], 404);
        }

        $data = $request->validate([
            'id_token' => ['required', 'string', 'max:16384'],
            'nonce' => ['required', 'string', 'max:255'],
        ]);

        try {
            $claims = $oidc->verifyIdToken($data['id_token'], $data['nonce'], (string) config('portal.partners.client_id'));
        } catch (OidcException $e) {
            PortalUsers::audit('login_failed', 'partners', null, null, ['reason' => Str::limit($e->getMessage(), 200, '')]);

            return response()->json(['error' => 'invalid_token', 'message' => 'id_token не прошёл проверку'], 401);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'temporarily_unavailable', 'message' => 'Портал недоступен'], 503);
        }

        // Один id_token — один токен API (id_token живёт 5 минут).
        if (! Cache::add('portal:partners-sso:'.hash('sha256', $data['id_token']), 1, now()->addMinutes(15))) {
            PortalUsers::audit('login_failed', 'partners', null, null, ['reason' => 'replay', 'sub' => $claims['sub']]);

            return response()->json(['error' => 'invalid_token', 'message' => 'id_token уже использован'], 401);
        }

        $sub = (string) $claims['sub'];
        $user = User::query()->where('portal_uuid', $sub)->first();
        if ($user === null || ! PortalUsers::isStaff($user) || $user->portal_partners_active !== true) {
            PortalUsers::audit('login_failed', 'partners', $user, null, [
                'reason' => $user === null ? 'unknown_sub' : (PortalUsers::isStaff($user) ? 'inactive' : 'not_staff'),
                'sub' => $sub,
            ]);

            return response()->json(['error' => 'user_not_found', 'message' => 'Сотрудник не найден или доступ к кабинету отозван'], 403);
        }

        $token = $user->createToken(self::TOKEN_NAME);
        PortalUsers::audit('login', 'partners', $user, null, ['sid' => $claims['sid'] ?? null]);

        return response()->json([
            'token' => $token->plainTextToken,
            'user' => $user->load([
                'country:id,name,currency_id',
                'country.currency:id,name,symbol_code',
                'procents' => function ($q) {
                    $q->latest()->limit(1);
                },
            ]),
            'sub' => $sub,
            'sid' => $claims['sid'] ?? null,
        ]);
    }
}
