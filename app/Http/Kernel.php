<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            // Портал сотрудников: отозванный доступ и закрытая порталом сессия выкидывают из админки.
            \App\Http\Middleware\EnsurePortalAccess::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'site.token' => \App\Http\Middleware\VerifySiteApiToken::class,
        // Server-to-server роуты, которые вызывает CRM (общий секрет X-Service-Token).
        'crm.token' => \App\Http\Middleware\VerifyCrmServiceToken::class,
        // После crm.token: organization_id из запроса CRM принадлежит её тенанту (sub_domains).
        'crm.organization' => \App\Http\Middleware\VerifyCrmTenantOrganization::class,
        // Служебный API Customer Success: Bearer CS_BILLING_TOKEN + X-CS-Actor.
        'cs.token' => \App\Http\Middleware\VerifyCsServiceToken::class,
        'click.token' => \App\Http\Middleware\VerifyClickCallbackToken::class,
        // Партнёрский портал partners.shamcrm.com (общий секрет X-Partners-Token).
        'partners.token' => \App\Http\Middleware\VerifyPartnersPortalToken::class,
        // Онбординг сотрудников: учебные демо (общий секрет X-Training-Token).
        'training.token' => \App\Http\Middleware\VerifyTrainingPortalToken::class,
        // Генерация PDF КП: сервисный токен + X-Offer-Actor, лимит 10/мин на actor.
        'offer.caller' => \App\Http\Middleware\VerifyCommercialOfferCaller::class,
        // Роли: role:admin — админка биллинга и денежные операции.
        'role' => \App\Http\Middleware\EnsureUserRole::class,
        // Партнёр с неодобренной заявкой не работает с API клиентов, КП и оплат.
        'partner.approved' => \App\Http\Middleware\EnsurePartnerApproved::class,
        // Provisioning API портала сотрудников: portal.service:billing / portal.service:partners.
        'portal.service' => \App\Http\Middleware\AuthenticatePortalService::class,
    ];
}
