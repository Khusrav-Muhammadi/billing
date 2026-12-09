<?php

namespace Tests\Unit;

use App\Http\Controllers\API\CommercialFooferController;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * T0.5a: утечки данных партнёрам и маршруты под публичным X-Site-Token.
 * Без БД: проверяем маршруты, лимитеры и SQL области видимости, запросы не выполняются.
 */
class DataExposureRoutesTest extends TestCase
{
    private function route(string $method, string $uri): ?\Illuminate\Routing\Route
    {
        return collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));
    }

    public function test_unused_site_token_routes_are_removed(): void
    {
        foreach ([
            ['GET', 'api/site/services'],
            ['POST', 'api/site/extra-services'],
            ['GET', 'api/site/referrals'],
            ['POST', 'api/site/referrals'],
        ] as [$method, $uri]) {
            $this->assertNull($this->route($method, $uri), "$method $uri должен быть удалён");
        }
    }

    public function test_site_token_routes_are_throttled_before_token_check(): void
    {
        foreach ([
            ['GET', 'api/site/catalog', 'throttle:site-read'],
            ['GET', 'api/site/organization', 'throttle:site-read'],
            ['POST', 'api/site/payment-link', 'throttle:site-write'],
            ['POST', 'api/site/renewal', 'throttle:site-write'],
            ['POST', 'api/site/ai-topup', 'throttle:site-write'],
        ] as [$method, $uri, $throttle]) {
            $route = $this->route($method, $uri);
            $this->assertNotNull($route, "$method $uri");

            $middleware = $route->gatherMiddleware();
            $throttleAt = array_search($throttle, $middleware, true);
            $tokenAt = array_search('site.token', $middleware, true);

            $this->assertNotFalse($throttleAt, "$uri: нет $throttle");
            $this->assertNotFalse($tokenAt, "$uri: нет site.token");
            $this->assertLessThan($tokenAt, $throttleAt, "$uri: лимит должен стоять до проверки токена");
        }
    }

    public function test_site_write_limiter_also_limits_per_organization(): void
    {
        $limiter = RateLimiter::limiter('site-write');
        $this->assertNotNull($limiter);

        $limits = $limiter(Request::create('/api/site/payment-link', 'POST', ['organization_id' => 42]));
        $keys = array_map(fn ($limit) => $limit->key, $limits);

        $this->assertCount(3, $limits);
        $this->assertSame($keys, array_unique($keys), 'одинаковые ключи делили бы один счётчик');
        $this->assertContains('org:42', $keys);
    }

    public function test_application_data_routes_require_sanctum(): void
    {
        foreach (['api/application-data', 'api/application-data/organizations', 'api/application-data/partners'] as $uri) {
            $route = $this->route('GET', $uri);
            $this->assertNotNull($route, $uri);
            $this->assertContains('auth:sanctum', $route->gatherMiddleware(), $uri);
        }
    }

    public function test_commercial_offer_preview_is_admin_only(): void
    {
        $route = $this->route('GET', 'commercial-offer-preview');
        $this->assertNotNull($route);

        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth', $middleware);
        $this->assertContains('role:admin', $middleware);
    }

    public function test_partner_organization_scope_skips_free_clients_unless_asked(): void
    {
        $partner = new User();
        $partner->forceFill(['id' => 7, 'role' => 'partner']);
        Auth::setUser($partner);

        $own = $this->scopedSql(false);
        $withFree = $this->scopedSql(true);

        $this->assertStringContainsString('`partner_id` = ?', $own);
        $this->assertStringNotContainsString('`partner_id` is null', $own);
        $this->assertStringContainsString('`partner_id` is null', $withFree);
    }

    public function test_unknown_role_sees_no_organizations(): void
    {
        $user = new User();
        $user->forceFill(['id' => 8, 'role' => 'accountant']);
        Auth::setUser($user);

        $this->assertStringContainsString('1 = 0', $this->scopedSql(false));
    }

    private function scopedSql(bool $includeFree): string
    {
        $query = Organization::query();
        $method = new \ReflectionMethod(CommercialFooferController::class, 'applyCurrentUserOrganizationScope');
        $method->setAccessible(true);
        $method->invoke(new CommercialFooferController(), $query, $includeFree);

        return $query->toSql();
    }
}
