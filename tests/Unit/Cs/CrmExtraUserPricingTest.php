<?php

use App\Models\Organization;
use App\Services\CommercialOffers\CrmExtraUserPricing;
use App\Services\Site\SiteOrganizationContextService;
use App\Services\Site\SitePaymentLinkService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/*
 * Цена доп. пользователя для CS — как в конструкторе КП CRM: цена организации важнее общей, ступени по числу
 * пользователей всего. Своя БД теста — отдельное соединение sqlite в памяти (рабочую БД не трогает).
 */
uses(TestCase::class);

beforeEach(function () {
    config([
        'database.connections.cs_pricing_memory' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
        'database.default' => 'cs_pricing_memory',
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'cache.default' => 'array',
    ]);
    DB::purge('cs_pricing_memory');
    expect(DB::connection()->getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');

    Schema::create('currencies', function (Blueprint $t) {
        $t->id();
        $t->string('symbol_code');
    });
    Schema::create('tariffs', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->boolean('is_tariff')->default(false);
        $t->boolean('is_extra_user')->default(false);
        $t->unsignedBigInteger('parent_tariff_id')->nullable();
        $t->boolean('is_public')->default(true);
        $t->boolean('is_one_time')->default(false);
        $t->boolean('can_increase')->default(false);
        $t->integer('user_count')->nullable();
        $t->timestamps();
    });
    Schema::create('tariff_included_services', function (Blueprint $t) {
        $t->unsignedBigInteger('tariff_id');
        $t->unsignedBigInteger('service_id');
        $t->integer('quantity')->default(1);
        $t->boolean('is_paid')->default(false);
        $t->timestamps();
    });
    Schema::create('prices', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('tariff_id');
        $t->unsignedBigInteger('organization_id')->nullable();
        $t->unsignedBigInteger('currency_id');
        $t->string('kind')->nullable();
        $t->decimal('sum', 14, 4);
        $t->date('start_date')->nullable();
        $t->date('date')->nullable();
        $t->timestamps();
    });
    Schema::create('extra_user_price_tiers', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('tariff_id');
        $t->unsignedBigInteger('organization_id')->nullable();
        $t->unsignedBigInteger('currency_id');
        $t->integer('min_total_users');
        $t->integer('max_total_users')->nullable();
        $t->decimal('unit_price', 14, 4);
        $t->date('start_date')->nullable();
        $t->date('end_date')->nullable();
        $t->timestamps();
    });

    DB::table('currencies')->insert([['id' => 1, 'symbol_code' => 'USD'], ['id' => 2, 'symbol_code' => 'UZS']]);
    // Тариф Pro: 10 пользователей; услуга «доп. пользователь» 5 USD / 60000 UZS; у тарифа старая цена kind=extra_user 9 USD.
    DB::table('tariffs')->insert([
        ['id' => 3, 'name' => 'Pro', 'is_tariff' => true, 'is_extra_user' => false, 'parent_tariff_id' => null, 'user_count' => 10],
        ['id' => 41, 'name' => 'Доп. пользователь Pro', 'is_tariff' => false, 'is_extra_user' => true, 'parent_tariff_id' => 3, 'user_count' => 1],
    ]);
    DB::table('prices')->insert([
        ['tariff_id' => 3, 'organization_id' => null, 'currency_id' => 1, 'kind' => 'base', 'sum' => 50, 'start_date' => null, 'date' => null],
        ['tariff_id' => 3, 'organization_id' => null, 'currency_id' => 1, 'kind' => 'extra_user', 'sum' => 9, 'start_date' => null, 'date' => null],
        ['tariff_id' => 41, 'organization_id' => null, 'currency_id' => 1, 'kind' => 'base', 'sum' => 5, 'start_date' => null, 'date' => null],
        ['tariff_id' => 41, 'organization_id' => null, 'currency_id' => 2, 'kind' => 'base', 'sum' => 60000, 'start_date' => null, 'date' => null],
    ]);
});

function eup(): CrmExtraUserPricing
{
    return new CrmExtraUserPricing;
}

function pro(): App\Models\Tariff
{
    return App\Models\Tariff::query()->findOrFail(3);
}

function tier(int $min, ?int $max, float $price, ?int $org = null, int $currency = 1, ?string $start = null, ?string $end = null): void
{
    DB::table('extra_user_price_tiers')->insert(['tariff_id' => 3, 'organization_id' => $org, 'currency_id' => $currency, 'min_total_users' => $min,
        'max_total_users' => $max, 'unit_price' => $price, 'start_date' => $start, 'end_date' => $end]);
}

it('без ступеней и цен организации — общая цена услуги доп. пользователя (не kind=extra_user тарифа)', function () {
    expect(eup()->prices(pro(), 77))->toBe(['USD' => 5.0, 'UZS' => 60000.0])
        ->and(eup()->unitPrice(pro(), 77, 'USD', 12))->toBe(5.0)
        ->and(eup()->serviceId(pro()))->toBe(41);
});

it('нет цен услуги доп. пользователя — цена kind=extra_user самого тарифа; нет цены в валюте — 0', function () {
    DB::table('prices')->where('tariff_id', 41)->delete();

    expect(eup()->prices(pro(), null))->toBe(['USD' => 9.0])
        ->and(eup()->unitPrice(pro(), null, 'UZS', 11))->toBe(0.0);
});

it('цена организации важнее общей в своей валюте; kind=extra_user организации — только где нет цены услуги', function () {
    DB::table('prices')->insert([
        ['tariff_id' => 41, 'organization_id' => 77, 'currency_id' => 1, 'kind' => 'base', 'sum' => 3, 'start_date' => null, 'date' => null],
        ['tariff_id' => 3, 'organization_id' => 77, 'currency_id' => 1, 'kind' => 'extra_user', 'sum' => 2, 'start_date' => null, 'date' => null],
        ['tariff_id' => 3, 'organization_id' => 77, 'currency_id' => 2, 'kind' => 'extra_user', 'sum' => 30000, 'start_date' => null, 'date' => null],
        ['tariff_id' => 41, 'organization_id' => 88, 'currency_id' => 1, 'kind' => 'base', 'sum' => 1, 'start_date' => null, 'date' => null],
    ]);

    expect(eup()->prices(pro(), 77))->toBe(['USD' => 3.0, 'UZS' => 30000.0])
        ->and(eup()->prices(pro(), null))->toBe(['USD' => 5.0, 'UZS' => 60000.0]);
});

it('цена на дату: просроченные и будущие не берутся, из действующих — с поздним началом', function () {
    $today = strtotime('2026-12-15');
    DB::table('prices')->insert([
        ['tariff_id' => 41, 'organization_id' => null, 'currency_id' => 1, 'kind' => 'base', 'sum' => 7, 'start_date' => '2026-12-01', 'date' => null],
        ['tariff_id' => 41, 'organization_id' => null, 'currency_id' => 1, 'kind' => 'base', 'sum' => 8, 'start_date' => '2027-01-01', 'date' => null],
        ['tariff_id' => 41, 'organization_id' => null, 'currency_id' => 2, 'kind' => 'base', 'sum' => 1, 'start_date' => '2026-12-10', 'date' => '2026-12-14'],
    ]);

    expect(eup()->prices(pro(), null, $today))->toBe(['USD' => 7.0, 'UZS' => 60000.0]);
});

it('ступени: по пользователям всего (тариф + доп.), границы включительно, «до» пусто — без верхней границы', function () {
    tier(11, 15, 4.5);
    tier(16, 30, 4.0);
    tier(31, null, 3.0);
    $at = fn (int $total) => eup()->unitPrice(pro(), null, 'USD', $total);

    expect($at(11))->toBe(4.5)->and($at(15))->toBe(4.5)->and($at(16))->toBe(4.0)->and($at(30))->toBe(4.0)
        ->and($at(31))->toBe(3.0)->and($at(500))->toBe(3.0)
        // ступени в валюте есть, но ни одна не подошла — 0, как в CRM (не базовая цена)
        ->and($at(10))->toBe(0.0)
        // в UZS ступеней нет — общая цена
        ->and(eup()->unitPrice(pro(), null, 'UZS', 12))->toBe(60000.0);
});

it('ступени важнее цены организации; ступени организации в валюте целиком заменяют общие', function () {
    DB::table('prices')->insert(['tariff_id' => 41, 'organization_id' => 77, 'currency_id' => 1, 'kind' => 'base', 'sum' => 3, 'start_date' => null, 'date' => null]);
    tier(1, null, 4.5);
    expect(eup()->unitPrice(pro(), 77, 'USD', 12))->toBe(4.5); // общая ступень бьёт цену организации

    tier(20, null, 2.0, 77);
    expect(eup()->unitPrice(pro(), 77, 'USD', 25))->toBe(2.0)
        ->and(eup()->unitPrice(pro(), 77, 'USD', 12))->toBe(0.0) // общие ступени USD для организации больше не действуют
        ->and(eup()->unitPrice(pro(), 88, 'USD', 12))->toBe(4.5)
        ->and(eup()->tiers(pro(), 77))->toBe(['USD' => [['from' => 20, 'to' => null, 'unit_price' => 2.0]]]);
});

it('ступени на дату и порядок как в CRM: min ↑, max ↑ (пусто последним), начало ↓', function () {
    $today = strtotime('2026-12-15');
    tier(11, null, 3.0);
    tier(11, 20, 4.0, null, 1, '2026-01-01');
    tier(11, 20, 4.2, null, 1, '2026-06-01');
    tier(11, 20, 9.9, null, 1, '2027-01-01');
    tier(11, 20, 9.8, null, 1, null, '2026-12-01');

    expect(CrmExtraUserPricing::tierPrice(eup()->tiers(pro(), null, $today)['USD'], 15))->toBe(4.2)
        ->and(eup()->unitPrice(pro(), null, 'USD', 25, $today))->toBe(3.0);
});

/* ---------- сайт не меняется, CS — по правилу CRM ---------- */

function sitePrices(): SitePaymentLinkService
{
    $ctx = Mockery::mock(SiteOrganizationContextService::class);
    $ctx->shouldReceive('resolve')->andReturn(['organization' => (new Organization)->forceFill(['id' => 77]), 'currency' => 'USD',
        'payer' => ['name' => 'A', 'phone' => '1', 'email' => 'a@b.c'], 'payment_method_codes' => ['visa', 'invoice']]);
    $ctx->shouldReceive('normalizePaymentType')->andReturnUsing(fn ($t) => $t);
    $ctx->shouldReceive('assertPaymentTypeAllowed');

    return new SitePaymentLinkService($ctx, app(App\Services\Site\SiteAiCartService::class));
}

it('сайт (без флага): прежняя цена прайслиста — ступени и цена организации не применяются', function () {
    tier(1, null, 4.5);
    DB::table('prices')->insert(['tariff_id' => 41, 'organization_id' => 77, 'currency_id' => 1, 'kind' => 'base', 'sum' => 3, 'start_date' => null, 'date' => null]);

    $q = sitePrices()->quote(['organization_id' => 77, 'payment_type' => 'invoice', 'period_months' => 3, 'tariff_id' => 3, 'extra_users' => 2], false);

    expect($q['items'][0])->toMatchArray(['id' => 41, 'type' => 'extra_users', 'quantity' => 2, 'unit_price' => 5.0, 'price' => 30.0]);

    // флаг с публичного пути игнорируется
    $public = sitePrices()->quote(['organization_id' => 77, 'payment_type' => 'invoice', 'period_months' => 3, 'tariff_id' => 3, 'extra_users' => 2, 'extra_user_pricing' => 'crm'], false);
    expect($public['items'][0])->toMatchArray(['unit_price' => 5.0, 'price' => 30.0]);
});

it('CS (extra_user_pricing=crm): цена как в КП доп. услуг CRM — ступень по «пользователи тарифа + добавляемые»', function () {
    tier(11, 12, 4.5);
    tier(13, null, 4.0);
    $q = fn (int $n) => sitePrices()->quote(['organization_id' => 77, 'payment_type' => 'invoice', 'period_months' => 3, 'tariff_id' => 3, 'extra_users' => $n, 'extra_user_pricing' => 'crm'], false, false)['items'][0];

    expect($q(2))->toMatchArray(['quantity' => 2, 'unit_price' => 4.5, 'price' => 27.0]) // 10 + 2 = 12
        ->and($q(3))->toMatchArray(['quantity' => 3, 'unit_price' => 4.0, 'price' => 36.0]); // 10 + 3 = 13
});

it('CS: ни одна ступень не подошла — ошибка extra_users, а не нулевая позиция', function () {
    tier(20, null, 4.0);

    expect(fn () => sitePrices()->quote(['organization_id' => 77, 'payment_type' => 'invoice', 'period_months' => 1, 'tariff_id' => 3, 'extra_users' => 1, 'extra_user_pricing' => 'crm'], false, false))
        ->toThrow(fn (ValidationException $e) => expect(array_key_first($e->errors()))->toBe('extra_users'));
});

it('extra-users для CS: ступени, цена организации и цены «подключение» / «продление» по правилу CRM', function () {
    tier(11, 13, 4.5);
    tier(14, null, 4.0);
    DB::table('prices')->insert(['tariff_id' => 41, 'organization_id' => 77, 'currency_id' => 2, 'kind' => 'base', 'sum' => 50000, 'start_date' => null, 'date' => null]);

    $subs = Mockery::mock(App\Services\Cs\CsSubscriptionService::class);
    $checkout = Mockery::mock(App\Services\Site\SiteOfferCheckoutService::class);
    $context = Mockery::mock(SiteOrganizationContextService::class);
    $svc = new App\Services\Cs\CsServiceConnectionService($subs, $checkout, $context, Mockery::mock(App\Services\Cs\CsServiceConnectionStore::class));
    $extra = (new App\Models\ConnectedClientServices)->forceFill(['quantity' => 3]);
    $extra->setRelation('tariff', (new App\Models\Tariff)->forceFill(['id' => 41, 'is_extra_user' => true]));
    $subs->shouldReceive('resolveServices')->andReturn(['ctx' => null, 'organization' => (new Organization)->forceFill(['id' => 77]), 'services' => collect([$extra])]);
    $checkout->shouldReceive('activeTariffId')->with(77)->andReturn(3);
    $context->shouldReceive('resolve')->with(77)->andReturn(['currency' => 'USD']);

    $r = $svc->extraUsers((new App\Models\Client)->forceFill(['id' => 5]), eup(), 2);

    // подключение +2: 10 + 2 = 12 → 4.5; продление +2: 10 + 3 + 2 = 15 → 4.0; UZS без ступеней — цена организации
    expect($r)->toMatchArray([
        'available' => true, 'current' => 3, 'add' => 2, 'currency' => 'USD', 'service_id' => 41,
        'tariff' => ['id' => 3, 'name' => 'Pro', 'users' => 10],
        'price' => '4.50', 'prices' => ['USD' => '4.50', 'UZS' => '50000.00'],
        'renewal_price' => '4.00', 'renewal_prices' => ['USD' => '4.00', 'UZS' => '50000.00'],
        'base_prices' => ['USD' => '5.00', 'UZS' => '50000.00'],
        'tiers' => ['USD' => [['from' => 11, 'to' => 13, 'unit_price' => '4.50'], ['from' => 14, 'to' => null, 'unit_price' => '4.00']]],
    ]);
});
