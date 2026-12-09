<?php

namespace Tests\Unit;

use App\Services\Site\DemoEmailAvailability;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DemoEmailAvailabilityTest extends TestCase
{
    private const EMAIL = 'zzprobe-subdomain-taken-20261002@gmail.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'demo.crm_check_email_url' => 'https://shamcrm.com/api/check-email',
            'demo.crm_check_subdomain_url' => 'https://shamcrm.com/api/checkDomain',
            'app.public_domains' => ['gmail.com'],
            'services.sham.crm_token' => 'test-service-token',
        ]);

        Cache::put('demo:email-dns:gmail.com', true, 60);
    }

    public function test_email_is_rejected_when_crm_tenant_already_exists(): void
    {
        Http::fake([
            'https://shamcrm.com/api/check-email*' => Http::response(false, 200),
            'https://shamcrm.com/api/checkDomain' => Http::response([
                'result' => true,
                'errors' => null,
            ], 200),
        ]);

        $check = $this->availability()->check(self::EMAIL);

        $this->assertFalse($check['available']);
        $this->assertSame(DemoEmailAvailability::REASON_SUBDOMAIN, $check['reason']);
        $this->assertSame(
            'Пользователь с таким поддоменом уже существует. Укажите другой email.',
            $check['message']
        );

        Http::assertSent(function ($request) {
            return $request->url() === 'https://shamcrm.com/api/checkDomain'
                && $request['domain'] === 'zzprobe-subdomain-taken-20261002'
                && $request->hasHeader('X-Service-Token', 'test-service-token');
        });
    }

    public function test_email_stays_available_when_crm_subdomain_is_free(): void
    {
        Http::fake([
            'https://shamcrm.com/api/check-email*' => Http::response(false, 200),
            'https://shamcrm.com/api/checkDomain' => Http::response([
                'result' => false,
                'errors' => null,
            ], 200),
        ]);

        $check = $this->availability()->check(self::EMAIL);

        $this->assertTrue($check['available']);
        $this->assertNull($check['reason']);
    }

    /** check-email в CRM закрыт billing.token: тот же GET и URL, но с X-Service-Token. */
    public function test_crm_email_check_sends_service_token(): void
    {
        config(['services.sham.crm_token' => 'test-service-token']);

        Http::fake([
            'https://shamcrm.com/api/check-email*' => Http::response(['exists' => true], 200),
            'https://shamcrm.com/api/checkDomain' => Http::response(['result' => false], 200),
        ]);

        $check = $this->availability()->check(self::EMAIL);

        $this->assertFalse($check['available']);
        $this->assertSame(DemoEmailAvailability::REASON_TAKEN, $check['reason']);

        Http::assertSent(function ($request) {
            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://shamcrm.com/api/check-email?')
                && $request['email'] === self::EMAIL
                && $request->header('X-Service-Token') === ['test-service-token'];
        });
    }

    /** CRM отвечает голым true/false: тело «1» значит «email занят», пустое — «свободен». */
    public function test_crm_bare_boolean_response_is_understood(): void
    {
        config(['services.sham.crm_token' => 'test-service-token']);

        Http::fake([
            'https://shamcrm.com/api/check-email*' => Http::response('1', 200),
            'https://shamcrm.com/api/checkDomain' => Http::response(['result' => false], 200),
        ]);

        $check = $this->availability()->check(self::EMAIL);
        $this->assertFalse($check['available']);
        $this->assertSame(DemoEmailAvailability::REASON_TAKEN, $check['reason']);
    }

    public function test_crm_empty_response_means_email_is_free(): void
    {
        config(['services.sham.crm_token' => 'test-service-token']);

        Http::fake([
            'https://shamcrm.com/api/check-email*' => Http::response('', 200),
            'https://shamcrm.com/api/checkDomain' => Http::response(['result' => false], 200),
        ]);

        $this->assertTrue($this->availability()->check(self::EMAIL)['available']);
    }

    /**
     * Карточка клиента в этом тесте не нужна: занятость решает ответ CRM.
     */
    private function availability(): DemoEmailAvailability
    {
        return new class extends DemoEmailAvailability {
            protected function clientExistsByEmail(string $email): bool
            {
                return false;
            }

            protected function clientExistsBySubdomain(string $subdomain): bool
            {
                return false;
            }
        };
    }
}
