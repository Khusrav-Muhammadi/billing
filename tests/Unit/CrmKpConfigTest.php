<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * KP-HF: генератор КП берёт прайс через CRM, CRM — из crm/kp-config с сервисным токеном.
 * Открытый get/application-data (цены всех организаций) не возвращается.
 */
class CrmKpConfigTest extends TestCase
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

    public function test_kp_config_requires_service_token(): void
    {
        $route = $this->route('GET', 'api/crm/kp-config');
        $this->assertNotNull($route);
        $this->assertContains('crm.token', $route->gatherMiddleware());
        $this->assertSame(
            'App\Http\Controllers\API\CommercialFooferController@crmKpConfig',
            $route->getActionName()
        );

        $this->getJson('/api/crm/kp-config?date=2026-12-09')->assertStatus(401);
        $this->getJson('/api/crm/kp-config', ['X-Service-Token' => 'wrong'])->assertStatus(401);
    }

    public function test_open_application_data_is_still_closed(): void
    {
        $this->assertNull($this->route('GET', 'api/get/application-data'));
        $this->assertContains($this->getJson('/api/get/application-data')->status(), [404, 405]);
    }
}
