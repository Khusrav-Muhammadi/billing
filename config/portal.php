<?php

/*
| Портал сотрудников (portal.shamcrm.com): вход сотрудников через портал (OIDC) и Provisioning API.
| Контракт — _plan/tasks/SSO-00-spec.md (T20), описание — docs/portal-integration.md.
| Всё выключено по умолчанию: без переменных биллинг работает как раньше.
|
| SSO и доступы — только для сотрудников shamCRM (users.role = admin). Партнёры, их менеджеры и клиенты
| входят как раньше, портал их не видит.
|
| Учётные записи кабинета партнёров (partners.shamcrm.com) — это те же пользователи биллинга, поэтому
| Provisioning API приложения partners тоже живёт здесь (/api/portal/partners/v1), со своим токеном.
*/

$portalUrl = rtrim((string) env('PORTAL_URL', 'https://portal.shamcrm.com'), '/');

return [

    // Адрес портала. Он же issuer в id_token и logout_token.
    'url' => $portalUrl,
    'issuer' => rtrim((string) env('PORTAL_ISSUER', $portalUrl), '/'),

    /*
    | Входящие вызовы портала (Provisioning API). Пустой токен — API приложения выключен (401).
    |  - billing  — /api/portal/v1/*           (provisioning_token приложения billing в портале);
    |  - partners — /api/portal/partners/v1/*  (provisioning_token приложения partners в портале).
    | allowed_ips — по желанию: IP или подсети через запятую. Пусто — без проверки IP.
    */
    'service_tokens' => [
        'billing' => env('PORTAL_SERVICE_TOKEN'),
        'partners' => env('PORTAL_PARTNERS_SERVICE_TOKEN'),
    ],
    'allowed_ips' => env('PORTAL_ALLOWED_IPS', ''),

    /*
    | Вход в админку биллинга через портал (OIDC: Authorization Code + PKCE S256, state, nonce).
    | Кнопка «Войти через портал» видна, только если enabled=true и задан client_secret.
    | max_age: вход в биллинг требует аутентификации в портале не старше часа (step-up), auth_time проверяется.
    */
    'sso' => [
        'enabled' => (bool) env('PORTAL_SSO_ENABLED', false),
        'client_id' => env('PORTAL_OIDC_CLIENT_ID', 'billing'),
        'client_secret' => env('PORTAL_OIDC_CLIENT_SECRET'),
        // Пусто — {APP_URL}/auth/portal/callback. В портале должен быть зарегистрирован ровно этот адрес.
        'redirect_uri' => env('PORTAL_OIDC_REDIRECT_URI'),
        'scopes' => 'openid email profile',
        'max_age' => (int) env('PORTAL_OIDC_MAX_AGE', 3600),
        'discovery_cache_minutes' => 60,
        'jwks_cache_minutes' => 60,
        // Допуск расхождения часов при проверке exp/iat/auth_time, секунд.
        'leeway' => 60,
        'timeout' => 10,
    ],

    /*
    | Вход в кабинет партнёров через портал. Кабинет сам проводит OIDC и присылает сюда (X-Partners-Token)
    | проверенный id_token: биллинг ещё раз проверяет подпись, iss, aud = client_id кабинета, срок и nonce,
    | находит сотрудника по portal_uuid и выдаёт токен API, как /api/login.
    */
    'partners' => [
        'enabled' => (bool) env('PORTAL_PARTNERS_SSO_ENABLED', false),
        'client_id' => env('PORTAL_PARTNERS_CLIENT_ID', 'partners'),
    ],

];
