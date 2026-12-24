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
use App\Services\Site\SitePaymentLinkService;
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

/* ---------- доп. пользователи ---------- */

it('только доп. пользователи без услуг проходят валидацию, без того и другого — 422', function () {
    $empty = (new CsController())->createServiceConnection(connRequest(['items' => [], 'extra_users' => 0]), 5, connService()[0]);
    $bad = (new CsController())->createServiceConnection(connRequest(['extra_users' => 10001]), 5, connService()[0]);

    expect($empty->getStatusCode())->toBe(422)->and($empty->getData(true)['error'])->toBe('validation_failed')
        ->and($bad->getStatusCode())->toBe(422);
});

it('ключ запроса: без доп. пользователей прежний, с ними — другой', function () {
    $a = CsServiceConnectionService::normalizeItems([['service_id' => 3]]);

    expect(CsServiceConnectionService::requestHash(5, $a, 1, '', 0))->toBe(CsServiceConnectionService::requestHash(5, $a, 1, ''))
        ->and(CsServiceConnectionService::requestHash(5, $a, 1, '', 2))->not->toBe(CsServiceConnectionService::requestHash(5, $a, 1, ''))
        ->and(CsServiceConnectionService::requestHash(5, [], 1, '', 2))->not->toBe(CsServiceConnectionService::requestHash(5, [], 1, '', 3));
});

it('доп. пользователи уходят в общий сервис доп. услуг полем extra_users', function () {
    $store = Mockery::mock(CsServiceConnectionStore::class);
    $store->shouldReceive('find')->andReturn(null);
    $saved = null;
    $store->shouldReceive('insert')->once()->andReturnUsing(function (array $row) use (&$saved) {
        $saved = $row;
    });
    [$svc, $subs, $checkout, $context] = connService($store);
    $subs->shouldReceive('resolveServices')->andReturn(['ctx' => null, 'organization' => (new Organization())->forceFill(['id' => 77]), 'services' => collect()]);
    $context->shouldReceive('resolve')->andReturn(['payment_method_codes' => ['visa']]);
    $checkout->shouldReceive('extraServices')->once()->withArgs(fn (array $payload, bool $publicOnly) => $publicOnly === false
        && $payload === ['organization_id' => 77, 'payment_type' => 'visa', 'period_months' => 3, 'services' => [], 'extra_users' => 4, 'extra_user_pricing' => 'crm'])
        ->andReturn(['offer_id' => 9, 'payment_id' => 15, 'payment_type' => 'visa', 'payment_url' => 'https://b/payment/15']);
    $svc->shouldReceive('present')->with(9)->andReturn(['id' => 9, 'extra_users' => 4]);

    $r = $svc->connect((new Client())->forceFill(['id' => 5]), [], null, 3, null, 'k-eu', 'cs', 4);

    expect($r['created'])->toBeTrue()
        ->and($saved['request_hash'])->toBe(CsServiceConnectionService::requestHash(5, [], 3, '', 4));
});

it('нет цены доп. пользователя в общем сервисе — код extra_user_price_not_found', function () {
    $e = CsServiceConnectionService::fromValidation(ValidationException::withMessages(['extra_users' => 'Нет цены доп. пользователя в UZS для тарифа «Pro».']));

    expect($e->errorCode)->toBe('extra_user_price_not_found')->and($e->httpStatus)->toBe(422);
});

it('цена доп. пользователей: без организации и без тарифа — available=false с причиной; текущее число — сумма quantity', function () {
    $prices = Mockery::mock(\App\Services\CommercialOffers\CrmExtraUserPricing::class);
    [$svc, $subs, $checkout] = connService();
    $extra = (new \App\Models\ConnectedClientServices())->forceFill(['quantity' => 3]);
    $extra->setRelation('tariff', (new \App\Models\Tariff())->forceFill(['id' => 41, 'is_extra_user' => true]));
    $subs->shouldReceive('resolveServices')->andReturn(
        ['ctx' => null, 'organization' => null, 'services' => collect()],
        ['ctx' => null, 'organization' => (new Organization())->forceFill(['id' => 77]), 'services' => collect([$extra])],
    );
    $checkout->shouldReceive('activeTariffId')->with(77)->andReturn(null);

    $noOrg = $svc->extraUsers((new Client())->forceFill(['id' => 5]), $prices);
    $noTariff = $svc->extraUsers((new Client())->forceFill(['id' => 5]), $prices);

    expect($noOrg)->toMatchArray(['available' => false, 'reason' => 'no_organization', 'current' => 0, 'price' => null, 'max' => 10000])
        ->and($noTariff)->toMatchArray(['available' => false, 'reason' => 'no_active_tariff', 'current' => 3, 'tariff' => null]);
});
