<?php

use App\Http\Controllers\Cs\CsController;
use App\Jobs\SendCsRenewalInvoiceEmailJob;
use App\Models\Client;
use App\Models\ConnectedClientServices;
use App\Models\Invoice;
use App\Models\Tariff;
use App\Services\Cs\CsRenewalException;
use App\Services\Cs\CsRenewalInvoiceService;
use App\Services\Cs\CsRenewalRequestStore;
use App\Services\CommercialOffers\CrmExtraUserPricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/* Продление: сумма из активных услуг, период, выбор способа оплаты, письмо, идемпотентность. Без БД. */
uses(TestCase::class);

beforeEach(function () {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.host' => '127.0.0.1',
        'database.connections.mysql.port' => 1,
        'database.connections.mysql.database' => 'cs_test_unreachable',
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
    ]);
});

function svc(float $total, int $quantity, bool $isTariff, string $name = 'Pro'): ConnectedClientServices
{
    $s = (new ConnectedClientServices())->forceFill(['service_total_amount' => $total, 'quantity' => $quantity]);
    $s->setRelation('tariff', (new Tariff())->forceFill(['id' => 1, 'name' => $name, 'is_tariff' => $isTariff]));

    return $s;
}

it('сумма счёта равна месячной сумме услуг, умноженной на месяцы', function () {
    $services = collect([svc(100.00, 1, true), svc(25.50, 2, false, 'Доп. пользователи')]);

    $lines = CsRenewalInvoiceService::buildLines($services, 3);

    expect(array_column($lines, 'price'))->toBe([300.0, 76.5])
        ->and(round(array_sum(array_column($lines, 'price')), 2))->toBe(round((100 + 25.5) * 3, 2));
});

it('услуги без суммы в счёт не попадают', function () {
    expect(CsRenewalInvoiceService::buildLines(collect([svc(0, 1, true)]), 1))->toBe([]);
});

it('период: от будущего paid_until, иначе от сегодня, плюс месяцы', function () {
    $today = Carbon::parse('2026-12-10');
    expect(CsRenewalInvoiceService::period('2027-01-31', 1, $today))->toBe(['from' => '2027-01-31', 'to' => '2027-02-28'])
        ->and(CsRenewalInvoiceService::period('2026-11-01', 2, $today))->toBe(['from' => '2026-12-10', 'to' => '2027-02-10'])
        ->and(CsRenewalInvoiceService::period(null, 12, $today))->toBe(['from' => '2026-12-10', 'to' => '2027-12-10']);
});

it('способ оплаты выбирается по последней оплате', function () {
    expect(CsRenewalInvoiceService::chooseMethod('payme', 'UZS'))->toBe('payme')
        ->and(CsRenewalInvoiceService::chooseMethod('click', 'uzs'))->toBe('click')
        ->and(CsRenewalInvoiceService::chooseMethod('payme', 'USD'))->toBe('invoice') // Payme и Click только в сумах
        ->and(CsRenewalInvoiceService::chooseMethod('alif', 'UZS'))->toBe('invoice')
        ->and(CsRenewalInvoiceService::chooseMethod('', 'UZS'))->toBe('invoice');
});

it('email маскируется как a***@domain', function () {
    expect(CsRenewalInvoiceService::maskEmail('ivan@example.com'))->toBe('i***@example.com');
});

function renewalService(?CsRenewalRequestStore $store = null, ?CrmExtraUserPricing $prices = null): CsRenewalInvoiceService
{
    return new CsRenewalInvoiceService(
        Mockery::mock(\App\Services\Cs\CsSubscriptionService::class),
        Mockery::mock(\App\Services\Payment\InvoiceProvider::class),
        Mockery::mock(\App\Services\Payment\PaymeMerchantService::class),
        Mockery::mock(\App\Services\Payment\ClickAdvancedShopService::class),
        $store ?? Mockery::mock(CsRenewalRequestStore::class),
        $prices ?? Mockery::mock(CrmExtraUserPricing::class),
    );
}

it('письмо ставится в очередь, если у клиента есть email', function () {
    Queue::fake();
    $invoice = (new Invoice())->forceFill(['id' => 5]);
    $client = (new Client())->forceFill(['name' => 'Acme', 'contact_person' => 'Иван']);

    $status = renewalService()->queueEmail($invoice, $client, 'ivan@example.com', 'UZS', 'https://pay.test/x');

    expect($status)->toBe('queued');
    Queue::assertPushed(SendCsRenewalInvoiceEmailJob::class, fn ($j) => $j->invoiceId === 5 && $j->to === 'ivan@example.com' && $j->paymentUrl === 'https://pay.test/x');
});

it('без email письмо не ставится, статус no_email', function () {
    Queue::fake();
    $status = renewalService()->queueEmail((new Invoice())->forceFill(['id' => 5]), new Client(), '', 'UZS', null);

    expect($status)->toBe('no_email');
    Queue::assertNothingPushed();
});

it('повтор по Idempotency-Key отдаёт тот же счёт и не шлёт второе письмо', function () {
    Queue::fake();
    $invoice = (new Invoice())->forceFill(['id' => 5]);
    $row = (object) ['request_hash' => CsRenewalInvoiceService::requestHash(7, 1), 'invoice_id' => 5, 'payment_method' => 'invoice'];

    $store = Mockery::mock(CsRenewalRequestStore::class);
    $store->shouldReceive('find')->with('key-1')->andReturn($row);
    $service = Mockery::mock(CsRenewalInvoiceService::class . '[findInvoice]', [
        Mockery::mock(\App\Services\Cs\CsSubscriptionService::class),
        Mockery::mock(\App\Services\Payment\InvoiceProvider::class),
        Mockery::mock(\App\Services\Payment\PaymeMerchantService::class),
        Mockery::mock(\App\Services\Payment\ClickAdvancedShopService::class),
        $store,
        Mockery::mock(CrmExtraUserPricing::class),
    ])->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('findInvoice')->with(5)->andReturn($invoice);

    $client = (new Client())->forceFill(['id' => 7]);
    $result = $service->issue($client, 1, 'key-1', 'dev@example.com');

    expect($result['created'])->toBeFalse()->and($result['invoice'])->toBe($invoice)->and($result['request'])->toBe($row);
    Queue::assertNothingPushed();
});

it('тот же ключ с другими параметрами даёт 409', function () {
    $store = Mockery::mock(CsRenewalRequestStore::class);
    $store->shouldReceive('find')->andReturn((object) ['request_hash' => CsRenewalInvoiceService::requestHash(7, 1), 'invoice_id' => 5]);

    $client = (new Client())->forceFill(['id' => 7]);
    try {
        renewalService($store)->issue($client, 6, 'key-1', 'a');
        $this->fail('нет исключения');
    } catch (CsRenewalException $e) {
        expect($e->httpStatus)->toBe(409)->and($e->errorCode)->toBe('idempotency_conflict');
    }
});

it('контроллер: без Idempotency-Key 400, months вне 1..12 даёт 422', function () {
    $controller = app(CsController::class);

    $noKey = $controller->createRenewalInvoice(Request::create('/x', 'POST'), 7, renewalService());
    expect($noKey->getStatusCode())->toBe(400);

    $req = Request::create('/x', 'POST', ['months' => 13]);
    $req->headers->set('Idempotency-Key', 'k');
    expect($controller->createRenewalInvoice($req, 7, renewalService())->getStatusCode())->toBe(422);
});

/* ---------- доп. пользователи при продлении (extra_users — итого после продления, как в КП продления CRM) ---------- */

function extraSvc(int $quantity): ConnectedClientServices
{
    $s = (new ConnectedClientServices())->forceFill(['service_total_amount' => 10 * $quantity, 'quantity' => $quantity]);
    $s->setRelation('tariff', (new Tariff())->forceFill(['id' => 41, 'name' => 'Доп. пользователь Pro', 'is_tariff' => false, 'is_extra_user' => true]));

    return $s;
}

function mainSvc(): ConnectedClientServices
{
    $s = (new ConnectedClientServices())->forceFill(['service_total_amount' => 100, 'quantity' => 1]);
    $s->setRelation('tariff', (new Tariff())->forceFill(['id' => 3, 'name' => 'Pro', 'is_tariff' => true, 'is_extra_user' => false, 'user_count' => 10]));

    return $s;
}

it('ключ запроса без extra_users прежний, с extra_users — другой', function () {
    expect(CsRenewalInvoiceService::requestHash(7, 1, null))->toBe(CsRenewalInvoiceService::requestHash(7, 1))
        ->and(CsRenewalInvoiceService::requestHash(7, 1, 5))->not->toBe(CsRenewalInvoiceService::requestHash(7, 1))
        ->and(CsRenewalInvoiceService::requestHash(7, 1, 5))->not->toBe(CsRenewalInvoiceService::requestHash(7, 1, 6));
});

it('extra_users не передан или равен текущему — продление без изменений', function () {
    $prices = Mockery::mock(CrmExtraUserPricing::class);
    $prices->shouldNotReceive('unitPrice');
    $services = collect([mainSvc(), extraSvc(3)]);

    expect(renewalService(null, $prices)->extraUsersLine($services, $services[0], null, 3, 'USD'))->toBeNull()
        ->and(renewalService(null, $prices)->extraUsersLine($services, $services[0], 3, 3, 'USD'))->toBeNull();
});

it('прирост доп. пользователей: строка по цене прайслиста × прирост × месяцы, услуга доп. пользователя тарифа', function () {
    $prices = Mockery::mock(CrmExtraUserPricing::class);
    // как КП продления CRM: ступень по «пользователи тарифа (10) + итог доп. (5)», цена организации 77
    $prices->shouldReceive('unitPrice')->withArgs(fn (Tariff $t, ?int $org, string $cur, int $total) => $t->id === 3 && $org === 77 && $cur === 'USD' && $total === 15)->andReturn(5.0);
    $prices->shouldReceive('serviceId')->andReturn(41);
    $services = collect([mainSvc(), extraSvc(3)]);

    $extra = renewalService(null, $prices)->extraUsersLine($services, $services[0], 5, 3, 'USD', 77);

    expect($extra)->toMatchArray(['total' => 5, 'add' => 2, 'service_id' => 41, 'unit_price' => 5.0])
        ->and($extra['line']['name'])->toBe('Доп. пользователи × 2 (3 мес.)')
        ->and($extra['line']['price'])->toBe(30.0)
        ->and($extra['line']['amount'])->toBe(3);
});

it('меньше текущего — 422 extra_users_below_current; нет цены — 422 extra_user_price_not_found', function () {
    $prices = Mockery::mock(CrmExtraUserPricing::class);
    $prices->shouldReceive('unitPrice')->andReturn(0.0);
    $services = collect([mainSvc(), extraSvc(3)]);
    $svc = renewalService(null, $prices);

    expect(fn () => $svc->extraUsersLine($services, $services[0], 2, 1, 'USD'))
        ->toThrow(fn (CsRenewalException $e) => expect([$e->errorCode, $e->httpStatus])->toBe(['extra_users_below_current', 422]));
    expect(fn () => $svc->extraUsersLine($services, $services[0], 4, 1, 'USD'))
        ->toThrow(fn (CsRenewalException $e) => expect([$e->errorCode, $e->httpStatus])->toBe(['extra_user_price_not_found', 422]));
    expect(fn () => $svc->extraUsersLine(collect([extraSvc(1)]), null, 4, 1, 'USD'))
        ->toThrow(fn (CsRenewalException $e) => expect($e->errorCode)->toBe('no_active_tariff'));
});

it('контроллер: extra_users вне 0..10000 даёт 422', function () {
    $r = Request::create('/x', 'POST', ['extra_users' => -1]);
    $r->headers->set('Idempotency-Key', 'k');

    expect(app(CsController::class)->createRenewalInvoice($r, 7, renewalService())->getStatusCode())->toBe(422);
});
