<?php

namespace App\Providers;

use App\Http\Middleware\VerifyPartnersPortalToken;
use App\Support\CrmHttp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // Межсерверные вызовы (CRM, партнёрский портал) идут с одного IP. Общий лимит
            // 60/мин по IP резал их: в 01:00 и 13:00 все тенанты CRM шлют client/activity,
            // проходили ~60 из ~540, остальные получали 429 и «последняя активность»
            // клиентов в биллинге застывала. С верным сервисным токеном общий лимит не
            // применяем; свои лимиты маршрутов (throttle:N,1) продолжают действовать.
            if ($this->hasValidServiceToken($request)) {
                return Limit::none();
            }

            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('cs-api', fn (Request $request) => Limit::perMinute(max(1, (int) config('cs.rate_limit', 120)))->by('cs:' . $request->ip()));

        // Маршруты под публичным X-Site-Token (фронт CRM). У лимитов одного лимитера разные by():
        // с одинаковым ключом они делили бы один счётчик.
        RateLimiter::for('site-read', function (Request $request) {
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(60)->by('min:' . $ip),
                Limit::perHour(600)->by('hour:' . $ip),
            ];
        });

        // Каждый вызов создаёт КП и оплату в статусе pending, поэтому лимит ещё и на организацию.
        RateLimiter::for('site-write', function (Request $request) {
            $ip = (string) $request->ip();
            $organizationId = (int) $request->input('organization_id', 0);

            return [
                Limit::perMinute(10)->by('min:' . $ip),
                Limit::perHour(60)->by('hour:' . $ip),
                Limit::perHour(30)->by('org:' . $organizationId),
            ];
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // Additional API routes for payment-related endpoints.
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/payments.php'));

            // Партнёрский портал partners.shamcrm.com (server-to-server, X-Partners-Token).
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/partner_program.php'));

            // Онбординг сотрудников: учебные демо (server-to-server, X-Training-Token). Без группы api: там общий лимит по IP.
            Route::middleware(\Illuminate\Routing\Middleware\SubstituteBindings::class)
                ->prefix('api')
                ->group(base_path('routes/training.php'));

            // Портал сотрудников: provisioning, back-channel logout, вход в кабинет партнёров (свои лимиты).
            Route::middleware(\Illuminate\Routing\Middleware\SubstituteBindings::class)
                ->prefix('api')
                ->group(base_path('routes/portal.php'));

            // Служебный API Customer Success. Без группы api: у неё свой лимитер по IP (60/мин),
            // здесь лимит из config/cs.php и проверка токена.
            Route::middleware(['throttle:cs-api', 'cs.token', \Illuminate\Routing\Middleware\SubstituteBindings::class])
                ->prefix('api/cs/v1')
                ->group(base_path('routes/cs.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /** X-Service-Token (CRM) или X-Partners-Token (портал) совпадает с секретом из .env. */
    private function hasValidServiceToken(Request $request): bool
    {
        $pairs = [
            [CrmHttp::HEADER, (string) config('services.sham.crm_token', '')],
            [VerifyPartnersPortalToken::HEADER, (string) config('partners_portal.token', '')],
        ];

        foreach ($pairs as [$header, $expected]) {
            $expected = trim($expected);
            $provided = trim((string) $request->header($header, ''));
            if ($expected !== '' && $provided !== '' && hash_equals($expected, $provided)) {
                return true;
            }
        }

        return false;
    }
}
