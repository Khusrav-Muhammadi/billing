<?php

namespace App\Services\Portal;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * OIDC-клиент биллинга к порталу (контракт 1 в SSO-00-spec.md).
 *
 * Authorization Code + PKCE (S256), state и nonce; max_age (step-up: вход в биллинг — с аутентификацией в портале
 * не старше часа) и проверка auth_time. Подпись id_token и logout_token проверяет firebase/php-jwt
 * по JWKS портала: только RS256, ключ выбирается по kid. JWKS и discovery кэшируются; неизвестный kid
 * (ротация ключа в портале) — JWKS перечитывается, но не чаще раза в минуту.
 */
final class OidcClient
{
    public const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    private const ALG = 'RS256';

    private const DISCOVERY_CACHE = 'portal:oidc:discovery';

    private const JWKS_CACHE = 'portal:oidc:jwks';

    /**
     * Вход через портал включён: флаг PORTAL_SSO_ENABLED и настроенный клиент.
     */
    public static function enabled(): bool
    {
        return (bool) config('portal.sso.enabled')
            && (string) config('portal.sso.client_id') !== ''
            && (string) config('portal.sso.client_secret') !== ''
            && (string) config('portal.issuer') !== '';
    }

    /**
     * Кабинет партнёров может обменять проверенный id_token на токен API биллинга (PartnersSsoController).
     */
    public static function partnersEnabled(): bool
    {
        return (bool) config('portal.partners.enabled')
            && (string) config('portal.partners.client_id') !== ''
            && (string) config('portal.issuer') !== '';
    }

    public function clientId(): string
    {
        return (string) config('portal.sso.client_id');
    }

    public function maxAge(): int
    {
        return max(0, (int) config('portal.sso.max_age', 3600));
    }

    public function issuer(): string
    {
        return (string) config('portal.issuer');
    }

    public function redirectUri(): string
    {
        $uri = (string) config('portal.sso.redirect_uri');

        return $uri !== '' ? $uri : route('portal.callback');
    }

    /**
     * Случайные state, nonce и code_verifier (RFC 7636: 43–128 символов) и code_challenge S256.
     *
     * @return array{state: string, nonce: string, verifier: string, challenge: string}
     */
    public static function newRequest(): array
    {
        $verifier = Str::random(64);

        return [
            'state' => Str::random(40),
            'nonce' => Str::random(40),
            'verifier' => $verifier,
            'challenge' => self::challenge($verifier),
        ];
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function authorizationUrl(string $state, string $nonce, string $challenge): string
    {
        $params = [
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'scope' => (string) config('portal.sso.scopes', 'openid email profile'),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ];
        if ($this->maxAge() > 0) {
            $params['max_age'] = $this->maxAge();
        }
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $endpoint = $this->endpoint('authorization_endpoint');

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /**
     * Код → токены. Возвращает проверенные claims id_token.
     *
     * @return array<string, mixed>
     */
    public function exchangeCode(string $code, string $verifier, string $nonce): array
    {
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $verifier,
        ];

        $request = $this->http()->asForm();
        $methods = $this->discovery()['token_endpoint_auth_methods_supported'] ?? null;
        if (is_array($methods) && $methods !== [] && ! in_array('client_secret_post', $methods, true)) {
            $request = $request->withBasicAuth(rawurlencode($this->clientId()), rawurlencode((string) config('portal.sso.client_secret')));
        } else {
            $params['client_id'] = $this->clientId();
            $params['client_secret'] = (string) config('portal.sso.client_secret');
        }

        $response = $request->post($this->endpoint('token_endpoint'), $params);
        if (! $response->successful()) {
            throw new OidcException('Портал не выдал токен (HTTP '.$response->status().').');
        }

        $idToken = $response->json('id_token');
        if (! is_string($idToken) || $idToken === '') {
            throw new OidcException('В ответе портала нет id_token.');
        }

        return $this->verifyIdToken($idToken, $nonce, $this->clientId(), $this->maxAge());
    }

    /**
     * Проверка id_token: подпись, iss, aud (= $clientId), exp, iat, nonce, sub; при $maxAge > 0 — ещё auth_time.
     *
     * @return array<string, mixed>
     */
    public function verifyIdToken(string $jwt, string $nonce, ?string $clientId = null, int $maxAge = 0): array
    {
        $claims = $this->decode($jwt);

        $this->checkIssuerAndAudience($claims, $clientId ?? $this->clientId());
        if (! isset($claims['exp'], $claims['iat'])) {
            throw new OidcException('В id_token нет exp или iat.');
        }
        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new OidcException('nonce в id_token не совпадает.');
        }
        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new OidcException('В id_token нет sub.');
        }
        if ($maxAge > 0) {
            // Step-up: портал должен был проверить пароль и код не раньше чем max_age секунд назад.
            $authTime = $claims['auth_time'] ?? null;
            if (! is_int($authTime) && ! is_float($authTime)) {
                throw new OidcException('В id_token нет auth_time.');
            }
            if (time() - (int) $authTime > $maxAge + (int) config('portal.sso.leeway', 60)) {
                throw new OidcException('Вход в портал слишком давний (auth_time старше max_age).');
            }
        }

        return $claims;
    }

    /**
     * Проверка logout_token (OpenID Connect Back-Channel Logout 1.0, раздел 2.6).
     *
     * @return array{sub: string|null, sid: string|null}
     */
    public function verifyLogoutToken(string $jwt): array
    {
        $claims = $this->decode($jwt);

        $this->checkIssuerAndAudience($claims, $this->clientId());
        if (! isset($claims['iat'])) {
            throw new OidcException('В logout_token нет iat.');
        }
        $events = $claims['events'] ?? null;
        if (! is_array($events) || ! array_key_exists(self::LOGOUT_EVENT, $events)) {
            throw new OidcException('В logout_token нет события back-channel logout.');
        }
        if (array_key_exists('nonce', $claims)) {
            throw new OidcException('В logout_token не должно быть nonce.');
        }

        $sub = is_string($claims['sub'] ?? null) && $claims['sub'] !== '' ? $claims['sub'] : null;
        $sid = is_string($claims['sid'] ?? null) && $claims['sid'] !== '' ? $claims['sid'] : null;
        if ($sub === null && $sid === null) {
            throw new OidcException('В logout_token нет ни sub, ни sid.');
        }

        // Повтор того же токена не принимаем (jti живёт дольше любого разумного exp).
        $jti = $claims['jti'] ?? null;
        if (is_string($jti) && $jti !== '' && ! Cache::add('portal:oidc:logout-jti:'.hash('sha256', $jti), 1, now()->addMinutes(30))) {
            throw new OidcException('logout_token уже использован.');
        }

        return ['sub' => $sub, 'sid' => $sid];
    }

    /**
     * Подпись (RS256, kid из JWKS портала), exp/nbf/iat с допуском leeway.
     *
     * @return array<string, mixed>
     */
    private function decode(string $jwt): array
    {
        $header = $this->header($jwt);
        if (($header['alg'] ?? null) !== self::ALG) {
            throw new OidcException('Токен подписан не RS256.');
        }
        $kid = $header['kid'] ?? null;
        if (! is_string($kid) || $kid === '') {
            throw new OidcException('В заголовке токена нет kid.');
        }

        $jwks = $this->jwks(false);
        if (! $this->hasKid($jwks, $kid)) {
            $jwks = $this->jwks(true);
        }
        if (! $this->hasKid($jwks, $kid)) {
            throw new OidcException('Ключ подписи с таким kid не найден в JWKS портала.');
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = (int) config('portal.sso.leeway', 60);
        try {
            $payload = JWT::decode($jwt, JWK::parseKeySet(['keys' => $jwks], self::ALG));
        } catch (Throwable $e) {
            throw new OidcException('Токен не прошёл проверку: '.$e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        /** @var array<string, mixed> */
        return json_decode((string) json_encode($payload), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function header(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new OidcException('Токен повреждён.');
        }

        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[0]));
        } catch (Throwable $e) {
            throw new OidcException('Заголовок токена повреждён.', 0, $e);
        }

        return is_object($header) ? (array) $header : [];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function checkIssuerAndAudience(array $claims, string $clientId): void
    {
        if (($claims['iss'] ?? null) !== $this->issuer()) {
            throw new OidcException('Токен выдан не порталом (iss).');
        }

        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if ($clientId === '' || ! in_array($clientId, $audiences, true)) {
            throw new OidcException('Токен выдан не для этого приложения (aud).');
        }
        if (count($audiences) > 1 && ($claims['azp'] ?? null) !== $clientId) {
            throw new OidcException('Токен выдан не для этого приложения (azp).');
        }
    }

    /**
     * Публичные ключи портала: только RSA для подписи, alg — RS256.
     *
     * @return list<array<string, mixed>>
     */
    private function jwks(bool $refresh): array
    {
        $ttl = now()->addMinutes((int) config('portal.sso.jwks_cache_minutes', 60));

        if ($refresh) {
            // Перечитать JWKS не чаще раза в минуту: поддельные kid не должны заставлять нас долбить портал.
            if (! Cache::add(self::JWKS_CACHE.':refresh', 1, now()->addMinute())) {
                /** @var list<array<string, mixed>> */
                return Cache::get(self::JWKS_CACHE, []);
            }
            $keys = $this->fetchJwks();
            Cache::put(self::JWKS_CACHE, $keys, $ttl);

            return $keys;
        }

        /** @var list<array<string, mixed>> */
        return Cache::remember(self::JWKS_CACHE, $ttl, fn () => $this->fetchJwks());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchJwks(): array
    {
        $response = $this->http()->get($this->endpoint('jwks_uri'));
        $keys = $response->successful() ? $response->json('keys') : null;
        if (! is_array($keys)) {
            throw new OidcException('Не удалось получить ключи портала (JWKS).');
        }

        $out = [];
        foreach ($keys as $key) {
            if (! is_array($key) || ($key['kty'] ?? null) !== 'RSA' || ! is_string($key['kid'] ?? null)) {
                continue;
            }
            if (isset($key['use']) && $key['use'] !== 'sig') {
                continue;
            }
            if (isset($key['alg']) && $key['alg'] !== self::ALG) {
                continue;
            }
            $key['alg'] = self::ALG;
            $out[] = $key;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $jwks
     */
    private function hasKid(array $jwks, string $kid): bool
    {
        foreach ($jwks as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function discovery(): array
    {
        /** @var array<string, mixed> */
        return Cache::remember(self::DISCOVERY_CACHE, now()->addMinutes((int) config('portal.sso.discovery_cache_minutes', 60)), function () {
            $response = $this->http()->get($this->issuer().'/.well-known/openid-configuration');
            $doc = $response->successful() ? $response->json() : null;
            if (! is_array($doc)) {
                throw new OidcException('Портал недоступен (discovery).');
            }
            if (($doc['issuer'] ?? null) !== $this->issuer()) {
                throw new OidcException('issuer в discovery не совпадает с PORTAL_ISSUER.');
            }

            return $doc;
        });
    }

    private function endpoint(string $name): string
    {
        $url = $this->discovery()[$name] ?? null;
        if (! is_string($url) || $url === '') {
            throw new OidcException("В discovery портала нет {$name}.");
        }
        if (app()->isProduction() && ! str_starts_with($url, 'https://')) {
            throw new OidcException("{$name} портала не https.");
        }

        return $url;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout((int) config('portal.sso.timeout', 10));
    }
}
