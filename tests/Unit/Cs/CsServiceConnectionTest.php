<?php

use App\Http\Controllers\Cs\CsController;
use App\Models\Client;
use App\Models\Organization;
use App\Services\Cs\CsRenewalException;
use App\Services\Cs\CsServiceConnectionService;
use App\Services\Cs\CsServiceConnectionStore;
use App\Services\Cs\CsSubscriptionService;
use App\Services\Site\SiteOfferCheckoutService;
use App\Services\Site\SiteOrganizationContextService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/* Подключение доп. услуг из CS: валидация, коды ошибок, идемпотентность, вызов общего сервиса подключения. Без БД. */
uses(TestCase::class);

beforeEach(function () {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.host' => '127.0.0.1',
        'database.connections.mysql.port' => 1,
        'database.connections.mysql.database' => 'cs_test_unreachable',
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'cache.default' => 'array',
    ]);
});

function connRequest(array $body, ?string $key = 'k-1'): Request
{
    $r = Request::create('/api/cs/v1/clients/5/service-connections', 'POST', $body);
    if ($key !== null) {
        $r->headers->set('Idempotency-Key', $key);
    }

    return $r;
}

/** @return array{0: CsServiceConnectionService, 1: Mockery\MockInterface, 2: Mockery\MockInterface} */
function connService(?CsServiceConnectionStore $store = null): array
{
    $subs = Mockery::mock(CsSubscriptionService::class);
    $checkout = Mockery::mock(SiteOfferCheckoutService::class);
    $context = Mockery::mock(SiteOrganizationContextService::class);
    $svc = Mockery::mock(CsServiceConnectionService::class . '[present]', [$subs, $checkout, $context, $store ?? Mockery::mock(CsServiceConnectionStore::class)]);

    return [$svc, $subs, $checkout, $context];
}

it('без Idempotency-Key отвечает 400 idempotency_key_required', function () {
    $res = (new CsController())->createServiceConnection(connRequest(['items' => [['service_id' => 1]]], null), 5, connService()[0]);

    expect($res->getStatusCode())->toBe(400)->and($res->getData(true)['error'])->toBe('idempotency_key_required');
});

it('пустой список услуг — 422 validation_failed', function () {
    $res = (new CsController())->createServiceConnection(connRequest(['items' => []]), 5, connService()[0]);

    expect($res->getStatusCode())->toBe(422)->and($res->getData(true)['error'])->toBe('validation_failed');
});

it('одинаковые услуги складываются, порядок не влияет на ключ запроса', function () {
    $a = CsServiceConnectionService::normalizeItems([['service_id' => 7, 'quantity' => 2], ['service_id' => 3], ['service_id' => 7, 'quantity' => 1]]);
    $b = CsServiceConnectionService::normalizeItems([['service_id' => 3, 'quantity' => 1], ['service_id' => 7, 'quantity' => 3]]);

    expect($a)->toBe([['service_id' => 3, 'quantity' => 1], ['service_id' => 7, 'quantity' => 3]])
        ->and(CsServiceConnectionService::requestHash(5, $a, 1, ''))->toBe(CsServiceConnectionService::requestHash(5, $b, 1, ''))
        ->and(CsServiceConnectionService::requestHash(5, $a, 1, ''))->not->toBe(CsServiceConnectionService::requestHash(5, $a, 3, ''));
});

it('ошибки общего сервиса превращаются в понятные коды', function () {
    $code = fn (array $e) => CsServiceConnectionService::fromValidation(ValidationException::withMessages($e))->errorCode;

    expect($code(['organization_id' => 'У организации нет активного тарифа. Сначала оформите подключение.']))->toBe('no_active_tariff')
        ->and($code(['currency' => 'Нет цены в UZS для «X».']))->toBe('price_not_found')
        ->and($code(['services' => 'Тариф нужно передавать в tariff_id, а не в услугах.']))->toBe('service_unavailable')
        ->and($code(['email' => 'У организации нет email.']))->toBe('payer_incomplete')
        ->and($code(['payment_type' => 'Для этой страны доступны только: visa.']))->toBe('payment_type_not_allowed');
});

it('по умолчанию счёт, если он доступен в стране, иначе первый способ', function () {
    expect(CsServiceConnectionService::defaultPaymentType(['alif', 'invoice']))->toBe('invoice')
        ->and(CsServiceConnectionService::defaultPaymentType(['visa']))->toBe('visa');
});

it('тот же ключ с другими услугами — 409 idempotency_conflict', function () {
    $store = Mockery::mock(CsServiceConnectionStore::class);
    $store->shouldReceive('find')->with('k-1')->andReturn((object) ['request_hash' => 'other', 'commercial_offer_id' => 9]);
    [$svc] = connService($store);

    expect(fn () => $svc->connect((new Client())->forceFill(['id' => 5]), [['service_id' => 1]], null, null, null, 'k-1', 'cs'))
        ->toThrow(fn (CsRenewalException $e) => expect([$e->errorCode, $e->httpStatus])->toBe(['idempotency_conflict', 409]));
});

it('повтор с тем же ключом отдаёт уже созданное подключение и не создаёт второе', function () {
    $items = [['service_id' => 4, 'quantity' => 2]];
    $hash = CsServiceConnectionService::requestHash(5, CsServiceConnectionService::normalizeItems($items), 1, '');
    $store = Mockery::mock(CsServiceConnectionStore::class);
    $store->shouldReceive('find')->andReturn((object) ['request_hash' => $hash, 'commercial_offer_id' => 9]);
    $store->shouldNotReceive('insert');
    [$svc, , $checkout] = connService($store);
    $checkout->shouldNotReceive('extraServices');
    $svc->shouldReceive('present')->with(9)->andReturn(['id' => 9, 'status' => 'pending']);

    $r = $svc->connect((new Client())->forceFill(['id' => 5]), $items, null, null, null, 'k-1', 'cs');

    expect($r)->toBe(['connection' => ['id' => 9, 'status' => 'pending'], 'created' => false]);
});

it('создаёт подключение общим сервисом доп. услуг (включая непубличные) и сохраняет ключ', function () {
    $store = Mockery::mock(CsServiceConnectionStore::class);
    $store->shouldReceive('find')->andReturn(null);
    $saved = null;
    $store->shouldReceive('insert')->once()->andReturnUsing(function (array $row) use (&$saved) {
        $saved = $row;
    });
    [$svc, $subs, $checkout, $context] = connService($store);
    $org = (new Organization())->forceFill(['id' => 77]);
    $subs->shouldReceive('resolveServices')->andReturn(['ctx' => null, 'organization' => $org, 'services' => collect()]);
    $context->shouldReceive('resolve')->with(77)->andReturn(['payment_method_codes' => ['alif', 'invoice']]);
    $checkout->shouldReceive('extraServices')->once()->withArgs(function (array $payload, bool $publicOnly) {
        return $publicOnly === false
            && $payload === ['organization_id' => 77, 'payment_type' => 'invoice', 'period_months' => 1, 'services' => [['id' => 4, 'quantity' => 2]]];
    })->andReturn(['offer_id' => 9, 'payment_id' => 15, 'payment_type' => 'invoice', 'payment_url' => 'https://b/payment/15', 'sum' => 200.0, 'currency' => 'UZS']);
    $svc->shouldReceive('present')->with(9)->andReturn(['id' => 9, 'amount' => '200.00', 'currency' => 'UZS', 'status' => 'pending']);

    $r = $svc->connect((new Client())->forceFill(['id' => 5]), [['service_id' => 4, 'quantity' => 2]], ' Нужно срочно ', null, null, 'k-1', 'am@example.com');

    expect($r['created'])->toBeTrue()
        ->and($r['connection']['status'])->toBe('pending')
        ->and($saved)->toMatchArray(['idempotency_key' => 'k-1', 'client_id' => 5, 'commercial_offer_id' => 9, 'payment_id' => 15, 'comment' => 'Нужно срочно', 'actor' => 'am@example.com']);
});

it('без организации в billing — 422 no_organization', function () {
    $store = Mockery::mock(CsServiceConnectionStore::class);
    $store->shouldReceive('find')->andReturn(null);
    [$svc, $subs] = connService($store);
    $subs->shouldReceive('resolveServices')->andReturn(['ctx' => null, 'organization' => null, 'services' => collect()]);

    expect(fn () => $svc->connect((new Client())->forceFill(['id' => 5]), [['service_id' => 4]], null, null, null, 'k-2', 'cs'))
        ->toThrow(fn (CsRenewalException $e) => expect([$e->errorCode, $e->httpStatus])->toBe(['no_organization', 422]));
});

it('ошибка общего сервиса (нет активного тарифа) отдаётся кодом no_active_tariff', function () {
    $store = Mockery::mock(CsServiceConnectionStore::class);
    $store->shouldReceive('find')->andReturn(null);
    $store->shouldNotReceive('insert');
    [$svc, $subs, $checkout, $context] = connService($store);
    $subs->shouldReceive('resolveServices')->andReturn(['ctx' => null, 'organization' => (new Organization())->forceFill(['id' => 77]), 'services' => collect()]);
    $context->shouldReceive('resolve')->andReturn(['payment_method_codes' => ['visa']]);
    $checkout->shouldReceive('extraServices')->andThrow(ValidationException::withMessages(['organization_id' => 'У организации нет активного тарифа. Сначала оформите подключение.']));

    expect(fn () => $svc->connect((new Client())->forceFill(['id' => 5]), [['service_id' => 4]], null, null, null, 'k-3', 'cs'))
        ->toThrow(fn (CsRenewalException $e) => expect([$e->errorCode, $e->httpStatus])->toBe(['no_active_tariff', 422]));
});
