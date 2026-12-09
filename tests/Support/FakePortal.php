<?php

namespace Tests\Support;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Портал для тестов: свои RSA-ключи (генерируются один раз на процесс), discovery, JWKS и token endpoint через Http::fake.
 */
final class FakePortal
{
    public const ISSUER = 'https://portal.test';

    public const CLIENT_ID = 'billing';

    /** @var array<string, array{private: string, jwk: array<string, string>}> */
    private static array $keys = [];

    /** Ответ token endpoint: id_token, который вернёт портал на обмен кода */
    public static ?string $idToken = null;

    /** Ключи, которые сейчас публикует JWKS портала */
    /** @var list<string> */
    public static array $published = ['k1'];

    public static int $jwksFetches = 0;

    public static function configure(): void
    {
        config([
            'portal.url' => self::ISSUER,
            'portal.issuer' => self::ISSUER,
            'portal.sso.enabled' => true,
            'portal.sso.client_id' => self::CLIENT_ID,
            'portal.sso.client_secret' => 'test-client-secret',
            'portal.sso.redirect_uri' => null,
            'portal.sso.max_age' => 3600,
            'portal.partners.enabled' => true,
            'portal.partners.client_id' => 'partners',
        ]);
        self::$idToken = null;
        self::$published = ['k1'];
        self::$jwksFetches = 0;

        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => fn () => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/oauth/authorize',
                'token_endpoint' => self::ISSUER.'/oauth/token',
                'jwks_uri' => self::ISSUER.'/oauth/jwks',
                'userinfo_endpoint' => self::ISSUER.'/oauth/userinfo',
                'end_session_endpoint' => self::ISSUER.'/oauth/logout',
                'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
                'id_token_signing_alg_values_supported' => ['RS256'],
                'code_challenge_methods_supported' => ['S256'],
                'backchannel_logout_supported' => true,
            ]),
            self::ISSUER.'/oauth/jwks' => function () {
                self::$jwksFetches++;

                return Http::response(['keys' => array_map(fn (string $kid) => self::key($kid)['jwk'], self::$published)]);
            },
            self::ISSUER.'/oauth/token' => fn () => self::$idToken !== null
                ? Http::response(['token_type' => 'Bearer', 'access_token' => 'at', 'expires_in' => 300, 'id_token' => self::$idToken])
                : Http::response(['error' => 'invalid_grant'], 400),
        ]);
    }

    /**
     * @return array{private: string, jwk: array<string, string>}
     */
    public static function key(string $kid): array
    {
        if (! isset(self::$keys[$kid])) {
            $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($res === false || ! openssl_pkey_export($res, $private)) {
                throw new RuntimeException('Не удалось создать тестовый RSA-ключ');
            }
            $details = openssl_pkey_get_details($res);
            if ($details === false) {
                throw new RuntimeException('Нет деталей ключа');
            }
            self::$keys[$kid] = [
                'private' => (string) $private,
                'jwk' => [
                    'kty' => 'RSA',
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'kid' => $kid,
                    'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                    'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
                ],
            ];
        }

        return self::$keys[$kid];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    public static function sign(array $claims, string $kid = 'k1', string $alg = 'RS256'): string
    {
        return JWT::encode($claims, self::key($kid)['private'], $alg, $kid);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function idToken(string $sub, string $nonce, array $overrides = [], string $kid = 'k1'): string
    {
        $now = time();

        return self::sign(array_merge([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => $sub,
            'email' => 'user@example.test',
            'name' => 'Сотрудник',
            'nonce' => $nonce,
            'sid' => 'sid-'.Str::random(8),
            'auth_time' => $now - 60,
            'iat' => $now,
            'exp' => $now + 300,
        ], $overrides), $kid);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function logoutToken(?string $sub, ?string $sid, array $overrides = []): string
    {
        $now = time();
        $claims = array_merge([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 120,
            'jti' => (string) Str::uuid(),
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass],
        ], array_filter(['sub' => $sub, 'sid' => $sid], fn ($v) => $v !== null), $overrides);

        return self::sign($claims);
    }
}
