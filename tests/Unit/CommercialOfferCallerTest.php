<?php

namespace Tests\Unit;

use App\Http\Middleware\VerifyCommercialOfferCaller;
use App\Support\CommercialOfferFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * KP-1: PDF КП (generateOffer, getCommercialOfferPdf) — только с сервисным токеном и X-Offer-Actor,
 * лимит 10/мин на actor, имя клиента без «/» и «..».
 */
class CommercialOfferCallerTest extends TestCase
{
    private const TOKEN = 'test-service-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sham.crm_token' => self::TOKEN, 'cache.default' => 'array']);
    }

    private function route(string $method, string $uri): ?\Illuminate\Routing\Route
    {
        return collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));
    }

    public static function endpoints(): array
    {
        return [
            'generateOffer' => ['api/generateOffer'],
            'getCommercialOfferPdf' => ['api/getCommercialOfferPdf'],
        ];
    }

    /** @dataProvider endpoints */
    public function test_route_is_behind_offer_caller(string $uri): void
    {
        $route = $this->route('POST', $uri);
        $this->assertNotNull($route);
        $this->assertContains('offer.caller', $route->gatherMiddleware());
    }

    /** @dataProvider endpoints */
    public function test_requires_service_token_and_actor(string $uri): void
    {
        $this->postJson('/' . $uri, [])->assertStatus(401);
        $this->postJson('/' . $uri, [], ['X-Service-Token' => 'wrong', 'X-Offer-Actor' => 'crm:acme-back:1'])->assertStatus(401);
        $this->postJson('/' . $uri, [], ['X-Service-Token' => self::TOKEN])->assertStatus(422)
            ->assertJsonMissingPath('errors');
        $this->postJson('/' . $uri, [], ['X-Service-Token' => self::TOKEN, 'X-Offer-Actor' => 'evil'])->assertStatus(422);

        // С токеном и actor доходим до валидации тела (PDF не строится).
        $this->postJson('/' . $uri, [], ['X-Service-Token' => self::TOKEN, 'X-Offer-Actor' => 'crm:acme-back:1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['client_name']);
    }

    public function test_rate_limit_is_per_actor(): void
    {
        RateLimiter::clear('commercial-offer:' . sha1('partner:42'));
        RateLimiter::clear('commercial-offer:' . sha1('partner:43'));
        $headers = ['X-Service-Token' => self::TOKEN, 'X-Offer-Actor' => 'partner:42'];

        for ($i = 0; $i < VerifyCommercialOfferCaller::MAX_PER_MINUTE; $i++) {
            $this->postJson('/api/generateOffer', [], $headers)->assertStatus(422);
        }

        $this->postJson('/api/generateOffer', [], $headers)
            ->assertStatus(429)
            ->assertHeader('Retry-After');
        // Чужой лимит не задет.
        $this->postJson('/api/generateOffer', [], ['X-Offer-Actor' => 'partner:43'] + $headers)->assertStatus(422);
    }

    public function test_requests_without_token_do_not_spend_actor_limit(): void
    {
        RateLimiter::clear('commercial-offer:' . sha1('partner:77'));

        for ($i = 0; $i < 15; $i++) {
            $this->postJson('/api/generateOffer', [], ['X-Offer-Actor' => 'partner:77'])->assertStatus(401);
        }

        $this->postJson('/api/generateOffer', [], ['X-Service-Token' => self::TOKEN, 'X-Offer-Actor' => 'partner:77'])
            ->assertStatus(422);
    }

    public function test_actor_format(): void
    {
        $this->assertSame('crm:acme-back:15', VerifyCommercialOfferCaller::normalizeActor(' crm:acme-back:15 '));
        $this->assertSame('crm:acme-back:ai', VerifyCommercialOfferCaller::normalizeActor('crm:acme-back:ai'));
        $this->assertSame('partner:42', VerifyCommercialOfferCaller::normalizeActor('partner:42'));
        $this->assertNull(VerifyCommercialOfferCaller::normalizeActor(''));
        $this->assertNull(VerifyCommercialOfferCaller::normalizeActor('admin:1'));
        $this->assertNull(VerifyCommercialOfferCaller::normalizeActor('crm:'));
        $this->assertNull(VerifyCommercialOfferCaller::normalizeActor("crm:a\nb"));
        $this->assertNull(VerifyCommercialOfferCaller::normalizeActor('crm:a:b:c'));
        $this->assertSame('Иван Иванов', VerifyCommercialOfferCaller::normalizeActorName("Иван\r\nИванов"));
    }

    public function test_client_name_is_sanitized(): void
    {
        $this->assertSame('etc passwd', CommercialOfferFile::sanitizeClientName('../../etc/passwd'));
        $this->assertSame('a b', CommercialOfferFile::sanitizeClientName('a\\b'));
        $this->assertSame('ООО «Рога и копыта»', CommercialOfferFile::sanitizeClientName('ООО «Рога и копыта»'));
        $this->assertSame('a.b', CommercialOfferFile::sanitizeClientName('a....b'));
        $this->assertSame('Клиент', CommercialOfferFile::sanitizeClientName('/../'));
        $this->assertStringNotContainsString('..', CommercialOfferFile::sanitizeClientName('x. . ..y'));
    }

    public function test_file_name_is_safe(): void
    {
        $name = CommercialOfferFile::fileName('../../x" y/z', '09.12.2026');
        $this->assertSame('КП_x_y_z_09-12-2026.pdf', $name);
        $this->assertStringNotContainsString('/', CommercialOfferFile::fileName("a\r\nb/..", '09.12.2026'));
        $this->assertSame('КП_ООО_Рога_и_копыта_09-12-2026.pdf', CommercialOfferFile::fileName('ООО «Рога и копыта»', '09.12.2026'));
    }
}
