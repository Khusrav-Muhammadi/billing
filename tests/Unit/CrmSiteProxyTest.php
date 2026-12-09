<?php

namespace Tests\Unit;

use App\Http\Controllers\API\SiteApplicationController;
use App\Http\Middleware\VerifyCrmTenantOrganization;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * T0.9: фронт CRM ходит в каталог и оплаты биллинга через бэкенд CRM (crm/site/*),
 * crm/referrals под сервисным токеном, ключи emailvalidation.io из env.
 *
 * Запускать на sqlite :memory: (DB_CONNECTION=sqlite DB_DATABASE=:memory:):
 * схема из двух таблиц создаётся здесь же, миграции проекта не нужны.
 */
class CrmSiteProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sham.crm_token' => 'test-service-token']);
    }

    private function route(string $method, string $uri): ?\Illuminate\Routing\Route
    {
        return collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));
    }

    public function test_crm_site_routes_require_service_token_and_tenant_check(): void
    {
        foreach ([
            ['GET', 'api/crm/site/catalog'],
            ['GET', 'api/crm/site/organization'],
            ['POST', 'api/crm/site/payment-link'],
            ['POST', 'api/crm/site/renewal'],
            ['POST', 'api/crm/site/ai-topup'],
        ] as [$method, $uri]) {
            $route = $this->route($method, $uri);
            $this->assertNotNull($route, "$method $uri");

            $middleware = $route->gatherMiddleware();
            $tokenAt = array_search('crm.token', $middleware, true);
            $orgAt = array_search('crm.organization', $middleware, true);

            $this->assertNotFalse($tokenAt, "$uri: нет crm.token");
            $this->assertNotFalse($orgAt, "$uri: нет crm.organization");
            $this->assertLessThan($orgAt, $tokenAt, "$uri: токен проверяется до запроса в БД");
        }
    }

    public function test_crm_referrals_require_service_token(): void
    {
        foreach ([['GET', 'api/crm/referrals'], ['POST', 'api/crm/referrals']] as [$method, $uri]) {
            $route = $this->route($method, $uri);
            $this->assertNotNull($route, "$method $uri");
            $this->assertContains('crm.token', $route->gatherMiddleware(), "$method $uri");
        }

        $this->getJson('/api/crm/referrals?sub_domain=acme')->assertStatus(401);
        $this->getJson('/api/crm/referrals?sub_domain=acme', ['X-Service-Token' => 'wrong'])->assertStatus(401);
    }

    public function test_crm_site_routes_reject_requests_without_service_token(): void
    {
        $this->getJson('/api/crm/site/organization?organization_id=1&sub_domains[]=acme')->assertStatus(401);
        $this->postJson('/api/crm/site/payment-link', ['organization_id' => 1, 'sub_domains' => ['acme']])->assertStatus(401);
    }

    public function test_tenant_check_passes_only_for_own_organization(): void
    {
        $this->createSchema();

        $passes = function (array $input): int {
            $request = Request::create('/api/crm/site/organization', 'GET', $input);

            return (new VerifyCrmTenantOrganization)
                ->handle($request, fn () => response()->json(['ok' => true]))
                ->getStatusCode();
        };

        Log::spy();

        $this->assertSame(200, $passes(['organization_id' => 10, 'sub_domains' => ['acme']]));
        // Поддомены тенанта: из tenant id и его доменов (например старый acme-new).
        $this->assertSame(200, $passes(['organization_id' => 10, 'sub_domains' => ['acme', 'acme-new']]));
        $this->assertSame(200, $passes(['organization_id' => '11', 'sub_domains' => ['ACME']]));

        // Организация другого клиента.
        $this->assertSame(403, $passes(['organization_id' => 20, 'sub_domains' => ['acme']]));
        // Несуществующая организация.
        $this->assertSame(403, $passes(['organization_id' => 999, 'sub_domains' => ['acme']]));
        // Без поддомена или с мусором вместо него.
        $this->assertSame(422, $passes(['organization_id' => 10]));
        $this->assertSame(422, $passes(['organization_id' => 10, 'sub_domains' => ['acme.shamcrm.com']]));
        $this->assertSame(422, $passes(['organization_id' => 'abc', 'sub_domains' => ['acme']]));

        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_email_validation_is_skipped_and_logged_without_api_key(): void
    {
        config([
            'services.emailvalidation.key' => null,
            'services.emailvalidation.backup_key' => null,
        ]);
        Http::fake();
        Log::spy();

        $result = $this->validateWithApi('someone@example.com');

        $this->assertTrue($result['deliverable']);
        $this->assertSame('skipped', $result['state']);
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_email_validation_uses_key_from_config(): void
    {
        config([
            'services.emailvalidation.key' => 'primary-test-key',
            'services.emailvalidation.backup_key' => 'backup-test-key',
        ]);
        Http::fake([
            'api.emailvalidation.io/*' => Http::sequence()
                ->push([], 429)
                ->push(['state' => 'deliverable', 'format_valid' => true, 'smtp_check' => true], 200),
        ]);

        $result = $this->validateWithApi('someone@example.com');

        $this->assertTrue($result['api_used']);
        $this->assertTrue($result['deliverable']);
        $sentKeys = collect(Http::recorded())->map(fn ($pair) => $pair[0]['apikey'])->all();
        $this->assertSame(['primary-test-key', 'backup-test-key'], $sentKeys);
    }

    public function test_email_validation_rate_limit_without_backup_does_not_break(): void
    {
        config([
            'services.emailvalidation.key' => 'primary-test-key',
            'services.emailvalidation.backup_key' => null,
        ]);
        Http::fake(['api.emailvalidation.io/*' => Http::response([], 429)]);

        $result = $this->validateWithApi('someone@example.com');

        $this->assertSame('rate_limited', $result['state']);
        $this->assertTrue($result['deliverable']);
    }

    private function validateWithApi(string $email): array
    {
        $method = new \ReflectionMethod(SiteApplicationController::class, 'validateWithApi');
        $method->setAccessible(true);

        return $method->invoke(new SiteApplicationController, $email);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('organizations');
        Schema::dropIfExists('clients');

        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('sub_domain')->nullable();
            $table->timestamps();
        });
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        DB::table('clients')->insert([
            ['id' => 1, 'sub_domain' => 'acme'],
            ['id' => 2, 'sub_domain' => 'other'],
        ]);
        DB::table('organizations')->insert([
            ['id' => 10, 'client_id' => 1, 'name' => 'Acme'],
            ['id' => 11, 'client_id' => 1, 'name' => 'Acme 2'],
            ['id' => 20, 'client_id' => 2, 'name' => 'Other'],
        ]);
    }
}
