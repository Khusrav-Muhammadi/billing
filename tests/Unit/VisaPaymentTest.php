<?php

use App\Events\CommercialOfferPaidStatusEvent;
use App\Exceptions\CheckoutUnavailableException;
use App\Listeners\CommercialOfferPaidStatusListener;
use App\Models\Ai\AiBalance;
use App\Models\Ai\CommercialOfferAiItem;
use App\Models\CommercialOffer;
use App\Models\Payment;
use App\Models\PaymentCheckoutAttempt;
use App\Models\User;
use App\Services\Ai\AiTariffPlanCatalogService;
use App\Services\ConnectedClientServices\ConnectedClientServicesRegistryService;
use App\Services\Payment\CardPaymentCurrencyService;
use App\Services\Payment\OctoCheckoutService;
use App\Services\Site\SiteCatalogService;
use App\Services\Site\SiteOfferCheckoutService;
use App\Services\Site\SiteOrganizationStatusService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/*
 * Оплата картой Visa (Octo): цена клиента в сомони → курс currency_rates → списание в USD.
 * Случаи: партнёр с USD, клиент из CRM, админ без партнёра, ИИ-счёт. Octo и почта подменены.
 */
uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 12:00:00');
    V::up();
    $this->octo = new class {
        /** @var array<string, array<string, mixed>> */
        public array $payments = [];
        public array $created = [];

        public function __invoke(HttpRequest $request)
        {
            $data = $request->data();
            $id = (string) $data['shop_transaction_id'];
            if (isset($data['total_sum'])) {
                $this->created[] = $data;
                $this->payments[$id] ??= ['shop_transaction_id' => $id, 'octo_payment_UUID' => 'uuid-' . $id, 'status' => 'created',
                    'octo_pay_url' => 'https://pay.octo.test/' . $id, 'total_sum' => (float) $data['total_sum'], 'currency' => $data['currency']];
            }

            return isset($this->payments[$id])
                ? Http::response(['error' => 0, 'data' => $this->payments[$id]])
                : Http::response(['error' => 5, 'errMessage' => 'payment not found']);
        }
    };
    Http::preventStrayRequests();
    Http::fake(['octo.test/*' => fn (HttpRequest $r) => ($this->octo)($r)]);
    $this->mock(App\Services\Mailing\BrevoMailService::class)->shouldReceive('sendWithView')->andReturn(true)->byDefault();
});

afterEach(fn () => Carbon::setTestNow());

function visaOffer(array $attributes = []): CommercialOffer
{
    $offer = new CommercialOffer();
    $offer->forceFill($attributes + [
        'organization_id' => V::TJ_ORG, 'tariff_id' => V::STANDART, 'status' => 'draft', 'request_type' => 'connection', 'currency' => 'TJS', 'payable_currency' => 'TJS',
        'grand_total' => 2820, 'period_total' => 2820, 'original_total' => 2820, 'payable_total' => 2820, 'period_months' => 6,
    ])->save();
    $offer->items()->create(['tariff_id' => V::STANDART, 'quantity' => 1, 'unit_price' => 470, 'months' => 6, 'total_price' => 2820]);

    return $offer;
}

function payOffer(TestCase $test, CommercialOffer $offer, string $type, float $sum, array $extra = [])
{
    return $test->actingAs(User::query()->findOrFail(1))->withoutMiddleware()->postJson('/client-payment', $extra + [
        'organization_id' => $offer->organization_id, 'commercial_offer_id' => $offer->id, 'name' => 'Орг', 'sum' => $sum, 'payment_type' => $type,
        'data' => [['name' => 'Тариф STANDART', 'price' => $sum]],
    ]);
}

function siteCheckout(): SiteOfferCheckoutService
{
    return app(SiteOfferCheckoutService::class);
}

// ---------- 1. Партнёр с валютой USD (FIN GROUP): как работало, так и работает

it('партнёр с USD: в Octo уходит сумма КП в долларах, второй раз не пересчитывается', function () {
    $offer = visaOffer(['partner_id' => 30, 'payable_currency' => 'USD', 'payable_total' => 313.07, 'conversion_rate' => 0.111016]);

    payOffer($this, $offer, 'octo', 313.07, ['partner_id' => 30])->assertOk();

    expect($this->octo->created)->toHaveCount(1)
        ->and($this->octo->created[0]['total_sum'])->toBe('313.07')
        ->and($this->octo->created[0]['currency'])->toBe('USD')
        ->and($offer->fresh()->only(['currency', 'payable_currency', 'payable_total', 'conversion_rate']))
        ->toBe(['currency' => 'TJS', 'payable_currency' => 'USD', 'payable_total' => '313.0700', 'conversion_rate' => '0.111016000000']);
});

it('КП партнёра сохранено по вчерашнему курсу: списываем сумму КП, а не отказываем', function () {
    $offer = visaOffer(['partner_id' => 30, 'payable_currency' => 'USD', 'payable_total' => 313.07, 'conversion_rate' => 0.111016]);

    payOffer($this, $offer, 'octo', 304.81, ['partner_id' => 30])->assertOk();

    expect($this->octo->created[0]['total_sum'])->toBe('313.07')
        ->and($this->octo->created[0]['basket'][0]['price'])->toBe('313.07');
});

it('сумму меньше КП из запроса не принимаем', function () {
    payOffer($this, visaOffer(), 'octo', 100)->assertStatus(422);

    expect($this->octo->created)->toBe([]);
});

// ---------- 2. Клиент платит из CRM

it('клиент из CRM: цена в сомони из каталога, карта списывает 313.07 USD, а не 234 из прайса USD', function () {
    $result = siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]);

    $offer = CommercialOffer::query()->findOrFail($result['offer_id']);
    expect($result)->toMatchArray(['currency' => 'USD', 'sum' => 313.07, 'price_currency' => 'TJS', 'price_sum' => 2820.0, 'payment_url' => url('/payment/' . $result['payment_id'])])
        ->and($offer->only(['currency', 'grand_total', 'payable_currency', 'payable_total', 'conversion_rate']))
        ->toBe(['currency' => 'TJS', 'grand_total' => '2820.0000', 'payable_currency' => 'USD', 'payable_total' => '313.0700', 'conversion_rate' => '0.111016130644'])
        ->and($offer->status_date?->toDateString())->toBe(now()->toDateString())
        ->and((string) $offer->items()->value('total_price'))->toBe('2820.0000')
        ->and((float) Payment::query()->find($result['payment_id'])->sum)->toBe(313.07)
        ->and($this->octo->created)->toBe([]); // ссылка появится при нажатии «Перейти к оплате»
});

it('услуга сверх включённой в тариф: приходит общее количество, оплачивается разница', function (int $quantity, float $total, float $card) {
    // В STANDART включено 2 шт. PACK.
    $result = siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6,
        'services' => [['id' => V::PACK, 'quantity' => $quantity]]]);

    $offer = CommercialOffer::query()->with('items')->findOrFail($result['offer_id']);
    $pack = $offer->items->firstWhere('tariff_id', V::PACK);
    expect($result['price_sum'])->toBe($total)
        ->and((float) $offer->grand_total)->toBe($total)
        ->and($result['sum'])->toBe($card)
        ->and($pack === null ? 0 : (int) $pack->quantity)->toBe(max(0, $quantity - 2));
})->with([[2, 2820.0, 313.07], [3, 3180.0, 353.04], [4, 3540.0, 393.0]]);
it('действует последний курс на сегодня, будущий не берём', function () {
    V::rate(9.2518, '2026-12-26');
    V::rate(5, '2027-01-01');

    $result = siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]);

    expect($result['sum'])->toBe(304.81);
});

it('нет курса: ни КП, ни платежа, ни ссылки', function () {
    DB::table('currency_rates')->delete();

    expect(fn () => siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]))
        ->toThrow(ValidationException::class, 'нет курса валюты');
    expect(CommercialOffer::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0)->and($this->octo->created)->toBe([]);

    payOffer($this, visaOffer(), 'octo', 2820)->assertStatus(422);
    expect(Payment::query()->count())->toBe(0)->and($this->octo->created)->toBe([]);
});

it('Узбекистан: счёт по-прежнему в сумах, без пересчёта', function () {
    $result = siteCheckout()->connection(['organization_id' => V::UZ_ORG, 'payment_type' => 'invoice', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]);

    expect($result)->toMatchArray(['currency' => 'UZS', 'sum' => 3000000.0, 'conversion_rate' => null]);
});

// ---------- Узбекистан: Payme и Click в CRM

function uzCheckout(string $type): array
{
    return siteCheckout()->connection(['organization_id' => V::UZ_ORG, 'payment_type' => $type, 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]);
}

it('клиенту из Узбекистана доступны Alif, Payme, Click и счёт, из Таджикистана — только Visa', function () {
    $codes = fn (int $org) => app(App\Services\Site\SiteOrganizationContextService::class)->resolve($org)['payment_method_codes'];
    expect($codes(V::UZ_ORG))->toBe(['alif', 'payme', 'click', 'invoice'])->and($codes(V::TJ_ORG))->toBe(['visa']);

    // Нет номера организации или настроек — кнопки, которая не сработает, не показываем.
    config(['services.click_advanced.service_id' => null]);
    expect($codes(V::UZ_ORG))->toBe(['alif', 'payme', 'invoice']);
    DB::table('organizations')->where('id', V::UZ_ORG)->update(['order_number' => null]);
    expect($codes(V::UZ_ORG))->toBe(['alif', 'invoice'])
        ->and(fn () => uzCheckout('payme'))->toThrow(ValidationException::class)
        ->and(fn () => siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'payme', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]))->toThrow(ValidationException::class);
});

it('Payme из CRM: ссылка на сумму в сумах, после оплаты КП оплачено', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    $result = uzCheckout('payme');
    expect($result)->toMatchArray(['currency' => 'UZS', 'sum' => 3000000.0, 'payment_type' => 'payme']);

    $this->get("/payment/{$result['payment_id']}")->assertOk()->assertSee('Payme')->assertSee('Перейти к оплате');
    $url = $this->post("/payment/{$result['payment_id']}/go", ['consent' => 1])->headers->get('Location');
    expect($url)->toStartWith('https://payme.test/')
        ->and(base64_decode(substr($url, strlen('https://payme.test/'))))->toBe('m=merchant;ac.order_number=123456789;a=300000000');

    $payme = app(App\Services\Payment\PaymeMerchantService::class);
    $payme->handle('CreateTransaction', ['id' => str_repeat('a', 24), 'time' => now()->getTimestampMs(), 'amount' => 300000000, 'account' => ['order_number' => '123456789']]);
    expect(data_get($payme->handle('PerformTransaction', ['id' => str_repeat('a', 24)]), 'result.state'))->toBe(2)
        ->and(CommercialOffer::query()->find($result['offer_id'])->status)->toBe('paid')
        ->and(Payment::query()->find($result['payment_id'])->paid_at)->not->toBeNull();
    Event::assertDispatchedTimes(CommercialOfferPaidStatusEvent::class, 1);
    $this->get("/payment/{$result['payment_id']}")->assertSee('уже оплачен');
});

it('Click из CRM: ссылка и оплата через Prepare и Confirm', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    $result = uzCheckout('click');
    $this->post("/payment/{$result['payment_id']}/go", ['consent' => 1])
        ->assertRedirect('https://my.click.uz/services/pay/?service_id=111&merchant_id=222&amount=3000000.00&transaction_param=123456789');

    $call = function (int $action, array $extra = []) {
        $p = ['click_paydoc_id' => 5001, 'attempt_trans_id' => 9001, 'service_id' => 111, 'action' => $action, 'sign_time' => '2026-12-26 12:00:00', 'params' => ['account' => '123456789', 'amount' => 3000000]] + $extra;
        $p['sign_string'] = md5('5001' . '9001' . '111' . 'click-secret' . implode('', $p['params']) . $action . $p['sign_time']);

        return app(App\Services\Payment\ClickAdvancedShopService::class)->handle($p);
    };
    $prepared = $call(1);
    expect($prepared['error'])->toBe(0)
        ->and($call(2, ['merchant_prepare_id' => $prepared['merchant_prepare_id'], 'error' => 0])['error'])->toBe(0)
        ->and(CommercialOffer::query()->find($result['offer_id'])->status)->toBe('paid');
});

it('Payme и Click списывают последнее КП: по старой ссылке не пускаем', function (string $type) {
    $old = uzCheckout($type);
    uzCheckout('invoice');

    $this->post("/payment/{$old['payment_id']}/go", ['consent' => 1])->assertRedirect(url("/payment/{$old['payment_id']}"))->assertSessionHasErrors('payment');
})->with(['payme', 'click']);

it('ИИ-счёт в Узбекистане пополняется через Payme', function () {
    AiBalance::query()->create(['organization_id' => V::UZ_ORG, 'currency_id' => 2, 'limited_balance' => 0, 'ai_balance' => 0, 'is_agent_enabled' => true]);
    siteCheckout()->aiTopUp(['organization_id' => V::UZ_ORG, 'payment_type' => 'payme', 'amount' => 50000]);
    $payme = app(App\Services\Payment\PaymeMerchantService::class);
    $payme->handle('CreateTransaction', ['id' => str_repeat('b', 24), 'time' => now()->getTimestampMs(), 'amount' => 5000000, 'account' => ['order_number' => '123456789']]);
    $payme->handle('PerformTransaction', ['id' => str_repeat('b', 24)]);

    expect((float) AiBalance::query()->value('ai_balance'))->toBe(50000.0);
});

// ---------- 3. Админ без партнёра

it('админ без партнёра: 2820 сомони не уходят как 2820 долларов', function () {
    $offer = visaOffer();

    payOffer($this, $offer, 'octo', 2820)->assertOk();

    expect($this->octo->created[0]['total_sum'])->toBe('313.07')->and($this->octo->created[0]['currency'])->toBe('USD')
        ->and($offer->fresh()->only(['currency', 'grand_total', 'payable_currency', 'payable_total', 'conversion_rate']))
        ->toBe(['currency' => 'TJS', 'grand_total' => '2820.0000', 'payable_currency' => 'USD', 'payable_total' => '313.0700', 'conversion_rate' => '0.111016130644']);
});

it('повторная карта считает от цены КП, а счёт после карты снова в сомони', function () {
    $offer = visaOffer();
    payOffer($this, $offer, 'octo', 2820)->assertOk();
    payOffer($this, $offer, 'octo', 2820)->assertOk();
    expect($this->octo->created[1]['total_sum'])->toBe('313.07')
        ->and(app(CardPaymentCurrencyService::class)->basePayable($offer->fresh()))->toBe(['currency' => 'TJS', 'total' => 2820.0, 'conversion_rate' => null]);

    payOffer($this, $offer, 'invoice', 2820)->assertOk();
    expect($offer->fresh()->only(['payable_currency', 'payable_total', 'conversion_rate', 'snapshot']))
        ->toBe(['payable_currency' => 'TJS', 'payable_total' => '2820.0000', 'conversion_rate' => null, 'snapshot' => null])
        ->and((float) Payment::query()->latest('id')->value('sum'))->toBe(2820.0);
});

it('сомони нельзя отправить в Alif и напрямую в Octo', function () {
    payOffer($this, visaOffer(), 'alif', 2820)->assertStatus(422);
    $payment = Payment::query()->create(['sum' => 2820, 'payment_type' => 'octo']);

    expect(fn () => app(OctoCheckoutService::class)->urlFor($payment, 'TJS'))->toThrow(CheckoutUnavailableException::class)
        ->and($this->octo->created)->toBe([]);
});

it('корзина Octo до цента равна сумме КП, даже если позиций много', function () {
    $offer = visaOffer(['grand_total' => 1000, 'payable_total' => 1000]);
    $items = array_map(fn (int $i) => ['name' => "Услуга {$i}", 'price' => $i === 7 ? 142.84 : 142.86], range(1, 7));

    payOffer($this, $offer, 'octo', 1000, ['data' => $items])->assertOk();

    $sent = $this->octo->created[0];
    expect(number_format(array_sum(array_map('floatval', array_column($sent['basket'], 'price'))), 2, '.', ''))->toBe($sent['total_sum'])
        ->and((string) $offer->fresh()->payable_total)->toBe(number_format((float) $sent['total_sum'], 4, '.', ''));
});

it('сохранение КП: сумма в чужой валюте или по чужому курсу пересчитывается на сервере', function () {
    $s = app(CardPaymentCurrencyService::class);

    // Партнёр взят из карточки клиента (USD), а браузер прислал итог в сомони.
    expect($s->normalizeSaved('TJS', 'USD', 'TJS', 2820, null, null)['payable_total'])->toBe(313.07)
        ->and($s->normalizeSaved('TJS', 'USD', 'USD', 313.0655, 0.111016, null)['payable_total'])->toBe(313.0655)
        ->and($s->normalizeSaved('TJS', 'USD', 'USD', 282.0, 0.1, null)['payable_total'])->toBe(313.07)
        ->and($s->normalizeSaved('TJS', 'TJS', 'TJS', 2820, 0.5, null))->toBe(['payable_total' => 2820.0, 'conversion_rate' => null])
        ->and($s->normalizeSaved('TJS', 'USD', 'TJS', 2820, null, '2020-01-01')['payable_total'])->toBe(313.07);
});

// ---------- 4. ИИ-счёт

it('ИИ-счёт: клиент вводит 100 сомони, карта списывает 11.10 USD, на счёт приходит 100 сомони', function () {
    AiBalance::query()->create(['organization_id' => V::TJ_ORG, 'currency_id' => 3, 'limited_balance' => 0, 'ai_balance' => 5, 'is_agent_enabled' => true]);
    $result = siteCheckout()->aiTopUp(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'amount' => 100]);
    $offer = CommercialOffer::query()->findOrFail($result['offer_id']);
    expect($result['sum'])->toBe(11.1)->and($offer->currency)->toBe('TJS')->and((float) $offer->grand_total)->toBe(100.0);

    $status = $offer->offerStatuses()->create(['status' => 'paid', 'status_date' => '2026-12-26']);
    app(CommercialOfferPaidStatusListener::class)->handle(new CommercialOfferPaidStatusEvent($offer, $status));

    expect((float) AiBalance::query()->value('ai_balance'))->toBe(105.0);
});

it('старое КП ИИ-счёта в USD зачисляется в валюте счёта по курсу', function () {
    AiBalance::query()->create(['organization_id' => V::TJ_ORG, 'currency_id' => 3, 'limited_balance' => 0, 'ai_balance' => 0, 'is_agent_enabled' => true]);
    $offer = visaOffer(['request_type' => 'ai_topup', 'currency' => 'USD', 'payable_currency' => 'USD', 'grand_total' => 10, 'payable_total' => 10]);

    app(App\Services\Ai\AiBalanceTopUpService::class)->topUpFromOffer($offer);

    expect((float) AiBalance::query()->value('ai_balance'))->toBe(90.077);
});

it('тариф ИИ из CRM входит в сумму и сохраняется в КП; цену считает сервер', function () {
    $this->mock(AiTariffPlanCatalogService::class)->shouldReceive('forCommercialOffer')->andReturn(collect([[
        'id' => V::AI_PLAN, 'name' => 'Чат', 'category' => 'chat', 'prices_by_currency' => ['TJS' => 310.0],
        'periods' => collect([['months' => 6, 'discount_percent' => 10.0]]),
    ]]));
    DB::table('ai_tariff_plans')->insert(['id' => V::AI_PLAN, 'name' => 'Чат', 'category' => 'chat']);

    $result = siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6,
        'services' => [['type' => 'ai_plan', 'plan_id' => V::AI_PLAN, 'period_months' => 6, 'balance_topup' => 50, 'price' => 1]]]);

    // 6 дней декабря из 31 = 60; 310 × 6 − 10 % = 1674; запас 50.
    $ai = CommercialOfferAiItem::query()->sole();
    expect($result['price_sum'])->toBe(2820.0 + 60 + 1674 + 50)
        ->and((float) $ai->current_month_amount)->toBe(60.0)->and((float) $ai->total_price)->toBe(1674.0)->and((float) $ai->balance_topup)->toBe(50.0)
        ->and($result['items'][1])->not->toHaveKey('ai')
        ->and(DB::table('commercial_offer_items')->count())->toBe(1);

    expect(fn () => siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6,
        'services' => [['type' => 'ai_plan', 'plan_id' => 999]]]))->toThrow(ValidationException::class);
});

// ---------- Продление: купленные пакеты

function connectService(int $tariffId, int $quantity, float $monthly, int $currency = 3): void
{
    DB::table('connected_client_services')->insert(['client_id' => V::TJ_ORG, 'tariff_id' => $tariffId, 'quantity' => $quantity, 'service_total_amount' => $monthly, 'offer_currency_id' => $currency, 'status' => true]);
}

it('продление включает купленные пакеты, даже если фронт их не прислал', function () {
    connectService(V::STANDART, 1, 470);
    connectService(V::PACK, 3, 180);
    connectService(V::PRIVATE_PACK, 1, 25);
    connectService(V::ONE_TIME, 1, 500);

    $result = siteCheckout()->renewal(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6,
        'services' => [['id' => V::PACK, 'quantity' => 2]]]);

    // Тариф 2820 + 3 канала × 60 × 6 = 1080 + особый пакет 25 × 6 = 150 (в прайсе цены нет, берём текущую).
    expect($result['price_sum'])->toBe(4050.0)
        ->and(DB::table('commercial_offer_items')->orderBy('id')->pluck('quantity', 'tariff_id')->map(fn ($q) => (int) $q)->all())->toBe([V::STANDART => 1, V::PACK => 3, V::PRIVATE_PACK => 1]);
});

// ---------- Действующий клиент: тариф второй раз не продаём

function cart(array $payload): array
{
    $result = siteCheckout()->connection($payload + ['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]);

    return [$result['request_type'], $result['price_sum'], CommercialOffer::query()->find($result['offer_id'])->items->mapWithKeys(fn ($i) => [$i->tariff_id => (int) $i->quantity])->all()];
}

it('«Подключить доп. услуги»: действующий клиент платит только за услуги', function () {
    connectService(V::STANDART, 1, 470);
    connectService(V::PRIVATE_PACK, 1, 25);

    // В тариф входят 2 канала, клиент выбрал 3: платит за один.
    expect(cart(['services' => [['id' => V::PACK, 'quantity' => 3]]]))->toBe(['connection_extra_services', 360.0, [V::PACK => 1]])
        ->and(fn () => cart(['services' => [['id' => V::PRIVATE_PACK, 'quantity' => 1]]]))->toThrow(ValidationException::class, 'Уже подключено');
});

it('смена тарифа, тот же тариф и доп. пользователи идут продлением и сохраняют пакеты', function () {
    connectService(V::BASE, 1, 200);
    connectService(V::PACK, 3, 180);

    // BASE каналов не включает, STANDART включает два из трёх купленных.
    expect(cart([]))->toBe(['renewal', 3180.0, [V::STANDART => 1, V::PACK => 1]])
        ->and(cart(['tariff_id' => V::BASE]))->toBe(['renewal', 2280.0, [V::BASE => 1, V::PACK => 3]]);
});

it('отключённый клиент платит за тариф заново, демо подключается впервые', function () {
    connectService(V::STANDART, 1, 470);
    DB::table('organizations')->where('id', V::TJ_ORG)->update(['has_access' => false]);
    expect(cart(['services' => [['id' => V::PACK, 'quantity' => 3]]]))->toBe(['renewal', 3180.0, [V::STANDART => 1, V::PACK => 1]]);

    DB::table('clients')->where('id', 10)->update(['is_demo' => true]);
    expect(cart([])[0])->toBe('connection');
});

it('Customer Success присылает, сколько добавить: включённое в тариф не вычитается', function () {
    connectService(V::STANDART, 1, 470);
    $result = siteCheckout()->extraServices(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'period_months' => 6, 'services' => [['id' => V::PACK, 'quantity' => 1]]], false);

    expect($result['price_sum'])->toBe(360.0);
});

it('статус организации и каталог отдают пакеты и курс карты; у BASE нет скидки за год', function () {
    connectService(V::STANDART, 1, 470);
    connectService(V::PACK, 3, 180);
    $this->mock(App\Services\Organizations\OrganizationValidityService::class)->shouldReceive('calculateValidUntil')->andReturn(null);
    Illuminate\Support\Facades\Schema::create('organization_connection_statuses', function ($t) { $t->id(); $t->unsignedBigInteger('organization_id'); $t->string('status'); $t->date('status_date')->nullable(); });
    $this->mock(AiTariffPlanCatalogService::class)->shouldReceive('forCommercialOffer')->andReturn(collect());

    $status = app(SiteOrganizationStatusService::class)->build(V::TJ_ORG);
    $catalog = app(SiteCatalogService::class)->build(V::TJ_ORG);
    $year = array_column($catalog['tariffs'], 'price_12_months', 'name');

    expect(array_column($status['payment_methods'], 'code'))->toBe(['visa'])
        ->and($status['services'])->toBe([['id' => V::PACK, 'name' => 'Доп. канал', 'quantity' => 3, 'price' => 60.0]])
        ->and($status['card_payment'])->toMatchArray(['currency' => 'USD', 'price_per_unit' => 9.0077])
        ->and($catalog['card_payment'])->toMatchArray(['currency' => 'USD', 'price_per_unit' => 9.0077])
        ->and($year)->toBe(['BASE' => 200.0, 'STANDART' => 399.5])
        ->and(app(SiteCatalogService::class)->build(V::UZ_ORG)['card_payment'])->toBeNull();
});

it('payable_amount услуги — сумма в долларах, а не деление на курс', function () {
    $offer = visaOffer(['payable_currency' => 'USD', 'payable_total' => 313.07, 'conversion_rate' => 0.111016]);
    $status = $offer->offerStatuses()->create(['status' => 'paid', 'status_date' => '2026-12-26']);

    app(ConnectedClientServicesRegistryService::class)->register($offer, $status);

    expect((float) DB::table('connected_client_services')->value('service_total_amount'))->toBe(470.0)
        ->and((float) DB::table('connected_client_services')->value('payable_amount'))->toBe(52.1775);
});

// ---------- Ссылка Octo при каждом нажатии

function paidPage(TestCase $test): array
{
    $r = siteCheckout()->connection(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => 6]);

    return [$r['payment_id'], fn () => $test->post('/payment/' . $r['payment_id'] . '/go', ['consent' => 1]), $r['offer_id']];
}

it('страница оплаты показывает доллары, цену в сомони и курс', function () {
    [$id] = paidPage($this);

    $this->get("/payment/{$id}")->assertOk()->assertSee('313.07 USD')->assertDontSee('по курсу')->assertSee('Перейти к оплате');
});

it('живая ссылка переиспользуется, после отказа банка и после 15 минут создаётся новая', function () {
    [$id, $go] = paidPage($this);

    $go()->assertRedirect("https://pay.octo.test/{$id}");
    $go()->assertRedirect("https://pay.octo.test/{$id}");
    expect($this->octo->created)->toHaveCount(1);

    $this->octo->payments[(string) $id]['status'] = 'canceled';
    $go()->assertRedirect("https://pay.octo.test/{$id}-2");

    Carbon::setTestNow('2026-12-26 12:20:00');
    $go()->assertRedirect("https://pay.octo.test/{$id}-3");
    expect(array_column($this->octo->created, 'total_sum'))->toBe(['313.07', '313.07', '313.07'])
        ->and(Payment::query()->find($id)->transaction_id)->toBe("uuid-{$id}-3");
});

it('платёж, начатый до обновления: отменённая ссылка из КП заменяется рабочей', function () {
    $payment = Payment::query()->create(['name' => 'x', 'phone' => '1', 'email' => 'a@example.test', 'sum' => 393, 'payment_type' => 'octo', 'transaction_id' => 'old-uuid', 'provider_status' => 'canceled']);
    $payment->paymentItems()->create(['service_name' => 'Тариф', 'price' => 393]);
    $offer = visaOffer(['payment_id' => $payment->id, 'payable_currency' => 'USD', 'payable_total' => 393, 'conversion_rate' => 0.111016, 'payment_link' => 'https://pay.octo.test/dead', 'status' => 'pending']);

    $this->post("/payment/{$payment->id}/go", ['consent' => 1])->assertRedirect("https://pay.octo.test/{$payment->id}-2");

    expect($offer->fresh()->payment_link)->toBe("https://pay.octo.test/{$payment->id}-2");
});

it('уже оплачено или платёж в обработке: вторую ссылку не даём', function () {
    [$id, $go] = paidPage($this);
    $go();
    $this->octo->payments[(string) $id]['status'] = 'waiting_for_capture';
    Carbon::setTestNow('2026-12-26 12:20:00');
    $go()->assertRedirect(url("/payment/{$id}"))->assertSessionHasErrors('payment');

    $this->octo->payments[(string) $id]['status'] = 'succeeded';
    $go()->assertRedirect(url("/payment/{$id}"))->assertSessionHasErrors('payment');

    Payment::query()->whereKey($id)->update(['paid_at' => now()]);
    $go()->assertRedirect(url("/payment/{$id}"));
    $this->get("/payment/{$id}")->assertSee('уже оплачен')->assertDontSee('Перейти к оплате</button>', false);
    expect($this->octo->created)->toHaveCount(1);
});

it('вебхук: оплата по любой ссылке засчитывается, отказ по старой не мешает новой, чужая сумма не проходит', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    [$id, $go, $offerId] = paidPage($this);
    $go();
    Carbon::setTestNow('2026-12-26 12:20:00');
    $go()->assertRedirect("https://pay.octo.test/{$id}-2");
    $hook = fn (string $shop, string $status) => $this->postJson('/api/client-payment/webhook/octo', ['octo_payment_UUID' => "uuid-{$shop}", 'status' => $status]);

    $this->octo->payments[(string) $id]['status'] = 'canceled';
    $hook((string) $id, 'canceled')->assertOk();
    expect(Payment::query()->find($id)->transaction_id)->toBe("uuid-{$id}-2")
        ->and(PaymentCheckoutAttempt::query()->orderBy('id')->pluck('status')->all())->toBe(['canceled', 'created']);

    $this->octo->payments["{$id}-2"] = ['status' => 'succeeded', 'total_sum' => 2820.0] + $this->octo->payments["{$id}-2"];
    $hook("{$id}-2", 'succeeded')->assertJson(['processed' => false, 'message' => 'Amount mismatch']);

    $this->octo->payments["{$id}-2"]['total_sum'] = 313.07;
    $hook("{$id}-2", 'succeeded')->assertJson(['processed' => true]);
    $hook("{$id}-2", 'succeeded')->assertJson(['processed' => false]);
    expect(CommercialOffer::query()->find($offerId)->status)->toBe('paid')->and(Payment::query()->find($id)->paid_at)->not->toBeNull();
    Event::assertDispatchedTimes(CommercialOfferPaidStatusEvent::class, 1);
});

// ---------- Уведомление банка потерялось, КП удалили или оплатили по прежней ссылке

function reconcile(TestCase $test): void
{
    Carbon::setTestNow(now()->addMinutes(10));
    $test->artisan('app:reconcile-online-payments')->assertSuccessful();
}

it('банк не прислал уведомление: оплату находит проверка по расписанию, один раз', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    [$id, $go, $offerId] = paidPage($this);
    $go();
    reconcile($this);
    expect(CommercialOffer::query()->find($offerId)->status)->toBe('pending');

    $this->octo->payments[(string) $id]['status'] = 'succeeded';
    reconcile($this);
    reconcile($this);

    expect(CommercialOffer::query()->find($offerId))->status->toBe('paid')->status_date->toDateString()->toBe('2026-12-26')
        ->and(Payment::query()->find($id)->paid_at)->not->toBeNull();
    Event::assertDispatchedTimes(CommercialOfferPaidStatusEvent::class, 1);
});

it('сверка находит и оплату по ссылке, созданной до таблицы попыток', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    $payment = Payment::query()->create(['name' => 'x', 'phone' => '1', 'email' => 'a@example.test', 'sum' => 393, 'payment_type' => 'octo', 'transaction_id' => 'uuid-old']);
    $offer = visaOffer(['payment_id' => $payment->id, 'payable_currency' => 'USD', 'payable_total' => 393, 'status' => 'pending']);
    $this->octo->payments[(string) $payment->id] = ['octo_payment_UUID' => 'uuid-old', 'status' => 'succeeded', 'total_sum' => 393, 'currency' => 'USD'];
    reconcile($this);

    expect($offer->fresh()->status)->toBe('paid');
});

it('страница возврата из банка показывает настоящий итог', function (string $status, string $text) {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    [$id, $go, $offerId] = paidPage($this);
    $go();
    $this->octo->payments[(string) $id]['status'] = $status;

    $this->get("/payment/success/{$id}")->assertOk()->assertSee($text);
    expect(CommercialOffer::query()->find($offerId)->status)->toBe($status === 'succeeded' ? 'paid' : 'pending');
})->with([['succeeded', 'Оплата принята'], ['canceled', 'не прошла'], ['created', 'обрабатыва']]);

it('клиент заплатил по прежней ссылке, когда в КП уже стояла новая: КП оплачено этим платежом', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    $offer = visaOffer();
    payOffer($this, $offer, 'octo', 2820)->assertOk();
    $first = Payment::query()->sole();
    payOffer($this, $offer->fresh(), 'octo', 2820)->assertOk();
    $second = Payment::query()->orderByDesc('id')->first();
    expect($offer->fresh()->payment_id)->toBe($second->id)->not->toBe($first->id);

    $this->octo->payments[(string) $first->id]['status'] = 'succeeded';
    $this->postJson('/api/client-payment/webhook/octo', ['octo_payment_UUID' => $first->transaction_id, 'status' => 'succeeded'])->assertJson(['processed' => true]);
    expect($offer->fresh())->status->toBe('paid')->payment_id->toBe($first->id);

    // Вторая оплата того же КП не удваивает деньги и остаётся в логе для возврата.
    $this->octo->payments[(string) $second->id]['status'] = 'succeeded';
    reconcile($this);
    Event::assertDispatchedTimes(CommercialOfferPaidStatusEvent::class, 1);
});

it('оплаченное КП нельзя вернуть в ожидание новой ссылкой', function () {
    $offer = visaOffer(['status' => 'paid']);
    $offer->offerStatuses()->create(['status' => 'paid', 'status_date' => '2026-12-26', 'payment_method' => 'card']);

    expect(payOffer($this, $offer, 'octo', 2820)->status())->toBeGreaterThanOrEqual(400);
    expect($offer->fresh()->status)->toBe('paid')->and($this->octo->created)->toBe([]);
});
