<?php

use App\Events\CommercialOfferPaidStatusEvent;
use App\Models\ClientDiscount;
use App\Models\ClientDiscountUsage;
use App\Models\CommercialOffer;
use App\Models\Payment;
use App\Models\User;
use App\Services\Ai\AiSubscriptionRegistryService;
use App\Services\ClientBalances\ClientBalanceRegistryService;
use App\Services\ClientPaymentRegistries\ClientPaymentRegistryService;
use App\Services\Cs\CsRenewalException;
use App\Services\Cs\CsRenewalInvoiceService;
use App\Services\DiscountExpenses\DiscountExpensesRegistryService;
use App\Services\Discounts\ClientDiscountService;
use App\Services\PartnerExpenses\PartnerExpensesRegistryService;
use App\Services\Payment\PaymeMerchantService;
use App\Services\Site\SiteOfferCheckoutService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/*
 * Скидки клиентам: виртуальные деньги и процент уменьшают сумму к оплате, а цена КП остаётся прежней.
 * БД — sqlite в памяти, Octo и почта подменены.
 */
uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 12:00:00');
    V::up();
    $this->octo = [];
    Http::preventStrayRequests();
    Http::fake(['octo.test/*' => function (HttpRequest $r) {
        $data = $r->data();
        if (!isset($data['total_sum'])) {
            return Http::response(['error' => 0, 'data' => ['status' => 'created']]);
        }
        $this->octo[] = $data;

        return Http::response(['error' => 0, 'data' => ['octo_payment_UUID' => 'u-' . count($this->octo), 'status' => 'created', 'octo_pay_url' => 'https://pay.octo.test/' . $data['shop_transaction_id']]]);
    }]);
    $this->mock(App\Services\Mailing\BrevoMailService::class)->shouldReceive('sendWithView')->andReturn(true)->byDefault();
});

afterEach(fn () => Carbon::setTestNow());

function giveMoney(float $amount, array $extra = []): ClientDiscount
{
    return ClientDiscount::query()->create($extra + ['organization_id' => V::TJ_ORG, 'type' => 'amount', 'amount' => $amount, 'currency_id' => 3, 'starts_on' => '2026-12-01', 'author_id' => 1]);
}

function givePercent(float $percent, array $extra = []): ClientDiscount
{
    return ClientDiscount::query()->create($extra + ['organization_id' => V::TJ_ORG, 'type' => 'percent', 'percent' => $percent, 'starts_on' => '2026-12-01', 'author_id' => 1]);
}

function discountOffer(array $attributes = []): CommercialOffer
{
    $offer = new CommercialOffer();
    $offer->forceFill($attributes + [
        'organization_id' => V::TJ_ORG, 'tariff_id' => V::STANDART, 'status' => 'draft', 'request_type' => 'connection', 'currency' => 'TJS', 'payable_currency' => 'TJS',
        'grand_total' => 2820, 'period_total' => 2820, 'original_total' => 2820, 'payable_total' => 2820, 'period_months' => 6, 'saved_at' => now(),
    ])->save();
    $offer->items()->create(['tariff_id' => V::STANDART, 'quantity' => 1, 'unit_price' => 470, 'months' => 6, 'total_price' => $offer->grand_total]);

    return $offer;
}

function createPayment(TestCase $test, CommercialOffer $offer, string $type, float $sum = 2820, array $extra = []): TestResponse
{
    return $test->actingAs(User::query()->findOrFail(1))->postJson('/client-payment', $extra + [
        'organization_id' => $offer->organization_id, 'commercial_offer_id' => $offer->id, 'name' => 'Орг', 'sum' => $sum, 'payment_type' => $type,
        'data' => [['name' => 'Тариф STANDART', 'price' => $sum]],
    ]);
}

function crmCheckout(int $org = V::TJ_ORG, string $type = 'visa', int $months = 6): array
{
    return app(SiteOfferCheckoutService::class)->connection(['organization_id' => $org, 'payment_type' => $type, 'tariff_id' => V::STANDART, 'extra_users' => 0, 'period_months' => $months]);
}

function usageStatuses(ClientDiscount $discount): array
{
    return $discount->usages()->orderBy('id')->pluck('status', 'commercial_offer_id')->all();
}

function remaining(ClientDiscount $discount): float
{
    return $discount->fresh()->remainingAmount($discount->usages()->get());
}

function markPaid(CommercialOffer $offer): App\Models\CommercialOfferStatus
{
    $offer->update(['status' => 'paid']);

    return $offer->offerStatuses()->create(['status' => 'paid', 'status_date' => '2026-12-26', 'payment_method' => 'invoice']);
}

function registryTables(): void
{
    Schema::create('client_payment_registries', function ($t) {
        $t->id(); $t->dateTime('date'); $t->string('payment_method')->nullable(); $t->string('request_type')->nullable();
        foreach (['organization_id', 'commercial_offer_id', 'partner_id', 'account_id', 'tariff_currency_id', 'payment_currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
        foreach (['gross_amount', 'net_amount', 'tariff_amount', 'payment_amount'] as $c) { $t->decimal($c, 20, 4)->default(0); }
        $t->timestamps();
    });
    Schema::create('discount_expenses', function ($t) {
        $t->id(); $t->dateTime('date');
        foreach (['client_id', 'partner_id', 'tariff_id', 'currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
        foreach (['discount_amount', 'original_amount', 'discount_percent'] as $c) { $t->decimal($c, 20, 4)->default(0); }
        $t->timestamps();
    });
    Schema::create('partner_expenses', function ($t) {
        $t->id(); $t->dateTime('date'); $t->string('request_type')->nullable();
        foreach (['client_id', 'partner_id', 'tariff_id', 'currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
        foreach (['partner_amount', 'original_amount', 'partner_percent'] as $c) { $t->decimal($c, 20, 4)->default(0); }
        $t->timestamps();
    });
    Schema::create('partner_procents', function ($t) { $t->id(); $t->unsignedBigInteger('partner_id'); $t->date('date')->nullable(); $t->decimal('procent_from_tariff', 8, 2); $t->decimal('procent_from_pack', 8, 2); $t->timestamps(); });
    Schema::table('client_balances', function ($t) { $t->dateTime('date')->nullable(); $t->timestamps(); });
}

// ---------- Без скидки ничего не меняется

it('нет скидок: суммы, ответ и КП прежние, в таблицы скидок ничего не пишется', function () {
    $result = crmCheckout();
    expect($result)->toMatchArray(['currency' => 'USD', 'sum' => 313.07, 'price_currency' => 'TJS', 'price_sum' => 2820.0])
        ->and($result)->not->toHaveKey('discount')
        ->and(CommercialOffer::query()->find($result['offer_id'])->only(['payable_currency', 'payable_total', 'conversion_rate', 'snapshot']))
        ->toBe(['payable_currency' => 'USD', 'payable_total' => '313.0700', 'conversion_rate' => '0.111016130644', 'snapshot' => null]);

    foreach (['invoice' => ['TJS', '2820.0000'], 'octo' => ['USD', '313.0700'], 'cash' => ['TJS', '2820.0000']] as $type => [$currency, $total]) {
        $offer = discountOffer();
        createPayment($this, $offer, $type)->assertOk();
        expect($offer->fresh()->only(['payable_currency', 'payable_total', 'grand_total']))->toBe(['payable_currency' => $currency, 'payable_total' => $total, 'grand_total' => '2820.0000'])
            ->and($offer->fresh()->clientDiscount())->toBeNull();
    }
    expect(ClientDiscountUsage::query()->count())->toBe(0);
});

it('скидка другой организации, истёкшая, отменённая и будущая не действуют', function () {
    givePercent(50, ['organization_id' => V::UZ_ORG]);
    givePercent(50, ['expires_on' => '2026-12-25']);
    givePercent(50, ['starts_on' => '2026-12-27']);
    giveMoney(500, ['canceled_at' => now(), 'canceled_by' => 1]);

    expect(crmCheckout()['sum'])->toBe(313.07);
    $offer = discountOffer();
    createPayment($this, $offer, 'invoice')->assertOk();
    expect((string) $offer->fresh()->payable_total)->toBe('2820.0000')
        ->and(ClientDiscountUsage::query()->count())->toBe(0);
});

it('срок действия включительно: в последний день скидка ещё есть', function () {
    givePercent(10, ['expires_on' => '2026-12-26']);

    expect(crmCheckout()['sum'])->toBe(281.76);
});

// ---------- Сумма, процент, остаток

it('виртуальные деньги: счёт меньше, цена КП прежняя, остаток переходит дальше', function () {
    $money = giveMoney(3000);
    $offer = discountOffer(['grand_total' => 1000, 'payable_total' => 1000]);
    giveMoney(100, ['organization_id' => V::UZ_ORG, 'currency_id' => 2]);
    $money->update(['amount' => 1200]);
    $second = discountOffer();

    createPayment($this, $offer, 'invoice', 1000)->assertStatus(422)->assertJsonFragment(['error' => "Скидка покрывает КП №{$offer->id} полностью, платить нечего. Откройте «Подключение» и нажмите «Подтвердить» у этого КП: статус «Оплачено», способ «Наличные»."]);
    createPayment($this, $second, 'invoice')->assertOk();

    // 1000 ушли в первое КП, оставшиеся 200 — во второе.
    $payment = Payment::query()->sole();
    expect((float) $payment->sum)->toBe(2620.0)->and((float) $payment->paymentItems()->sole()->price)->toBe(2620.0)
        ->and($second->fresh()->only(['grand_total', 'payable_total', 'payment_id']))->toBe(['grand_total' => '2820.0000', 'payable_total' => '2620.0000', 'payment_id' => $payment->id])
        ->and((string) $second->items()->value('total_price'))->toBe('2820.0000')
        ->and(remaining($money))->toBe(0.0);
});

it('процент на одну оплату: вторая оплата уже без скидки', function () {
    $percent = givePercent(10);
    $first = discountOffer();
    $second = discountOffer();

    createPayment($this, $first, 'invoice')->assertOk();
    createPayment($this, $second, 'invoice')->assertOk();

    expect((string) $first->fresh()->payable_total)->toBe('2538.0000')
        ->and((string) $second->fresh()->payable_total)->toBe('2820.0000')
        ->and(usageStatuses($percent))->toBe([$first->id => 'reserved']);
});

it('процент на все оплаты действует каждый раз', function () {
    givePercent(10, ['is_reusable' => true]);
    foreach ([discountOffer(), discountOffer()] as $offer) {
        createPayment($this, $offer, 'invoice')->assertOk();
        expect((string) $offer->fresh()->payable_total)->toBe('2538.0000');
    }
});

it('процент и деньги вместе: сначала самый большой процент, потом деньги, которые раньше сгорят', function () {
    givePercent(5);
    $percent = givePercent(10);
    $late = giveMoney(1000);
    $soon = giveMoney(300, ['expires_on' => '2026-12-31']);
    $offer = discountOffer();

    createPayment($this, $offer, 'invoice')->assertOk();

    // 2820 − 282 = 2538, минус 300 и 1000.
    expect((string) $offer->fresh()->payable_total)->toBe('1238.0000')
        ->and((float) $percent->usages()->value('amount'))->toBe(282.0)
        ->and(remaining($soon))->toBe(0.0)->and(remaining($late))->toBe(0.0)
        ->and(ClientDiscountUsage::query()->count())->toBe(3);
});

it('внешние услуги и пополнение ИИ-счёта внутри КП скидка не уменьшает', function () {
    DB::table('tariffs')->insert(['id' => 90, 'name' => 'Чужой сервис', 'is_external' => true]);
    givePercent(50);
    $offer = discountOffer(['grand_total' => 2820]);
    $offer->items()->create(['tariff_id' => 90, 'quantity' => 1, 'unit_price' => 600, 'months' => 1, 'total_price' => 600]);
    $offer->aiItems()->create(['plan_id' => V::AI_PLAN, 'balance_topup' => 100]);
    $offer->update(['grand_total' => 3520, 'payable_total' => 3520]);

    createPayment($this, $offer, 'invoice', 3520)->assertOk();

    expect((string) $offer->fresh()->payable_total)->toBe('2110.0000')->and($offer->fresh()->clientDiscount()['base'])->toBe(2820.0);
});

it('пополнение ИИ-счёта из CRM — всегда на полную сумму', function () {
    givePercent(50, ['is_reusable' => true]);
    $result = app(SiteOfferCheckoutService::class)->aiTopUp(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'amount' => 100]);

    expect($result['sum'])->toBe(11.1)->and($result)->not->toHaveKey('discount')->and(ClientDiscountUsage::query()->count())->toBe(0);
});

it('скидка в другой валюте, чем КП, пересчитывается по курсу; без курса оплата не создаётся', function () {
    $money = giveMoney(900.77);
    $offer = discountOffer(['currency' => 'USD', 'payable_currency' => 'USD', 'grand_total' => 313, 'payable_total' => 313]);
    createPayment($this, $offer, 'invoice', 313)->assertOk();
    expect((string) $offer->fresh()->payable_total)->toBe('213.0000')->and(remaining($money))->toBe(0.0);

    DB::table('currency_rates')->delete();
    giveMoney(100);
    $next = discountOffer(['currency' => 'USD', 'payable_currency' => 'USD', 'grand_total' => 313, 'payable_total' => 313]);
    createPayment($this, $next, 'invoice', 313)->assertStatus(422)->assertJsonFragment(['error' => 'Ошибка при создании платежа: Нет курса TJS → USD. Добавьте курс в разделе «Курсы валют» и повторите.']);
    expect((string) $next->fresh()->payable_total)->toBe('313.0000')->and(Payment::query()->count())->toBe(1);
});

// ---------- Карта, повторная ссылка, Payme

it('Visa: скидка считается в сомони, потом сумма переводится в доллары', function () {
    giveMoney(282);
    $offer = discountOffer();

    createPayment($this, $offer, 'octo')->assertOk();

    expect($this->octo[0]['total_sum'])->toBe('281.76')->and($this->octo[0]['currency'])->toBe('USD')
        ->and($offer->fresh()->only(['grand_total', 'payable_currency', 'payable_total']))->toBe(['grand_total' => '2820.0000', 'payable_currency' => 'USD', 'payable_total' => '281.7600']);
});

it('повторная ссылка и смена способа оплаты не применяют скидку второй раз', function () {
    $money = giveMoney(500);
    $offer = discountOffer();

    foreach (['octo', 'octo', 'invoice', 'cash', 'octo'] as $type) {
        createPayment($this, $offer, $type)->assertOk(); // генератор и копии у партнёров шлют полную сумму
    }

    expect(array_column($this->octo, 'total_sum'))->toBe(['257.56', '257.56', '257.56'])
        ->and((float) Payment::query()->where('payment_type', 'invoice')->value('sum'))->toBe(2320.0)
        ->and(app(ClientDiscountService::class)->fullPayable($offer->fresh()))->toBe(['currency' => 'TJS', 'total' => 2820.0, 'conversion_rate' => null])
        ->and($money->usages()->count())->toBe(1)->and(remaining($money))->toBe(0.0);
});

it('сумму меньше полной цены КП из запроса по-прежнему не принимаем', function () {
    givePercent(10);
    createPayment($this, discountOffer(), 'invoice', 2538)->assertStatus(422);

    expect(Payment::query()->count())->toBe(0)->and(ClientDiscountUsage::query()->count())->toBe(0);
});

it('скидку отменили до оплаты: новая ссылка снова на полную сумму', function () {
    $percent = givePercent(10);
    $offer = discountOffer();
    createPayment($this, $offer, 'octo')->assertOk();
    $percent->update(['canceled_at' => now()]);

    createPayment($this, $offer, 'invoice')->assertOk();

    expect($offer->fresh()->only(['payable_currency', 'payable_total', 'conversion_rate', 'snapshot']))
        ->toBe(['payable_currency' => 'TJS', 'payable_total' => '2820.0000', 'conversion_rate' => null, 'snapshot' => null])
        ->and(usageStatuses($percent))->toBe([$offer->id => 'released']);
});

it('партнёр платит за клиента в долларах: его сумма уменьшается в той же доле', function () {
    givePercent(10);
    $offer = discountOffer(['partner_id' => 30, 'payer_type' => 'partner', 'payable_currency' => 'USD', 'payable_total' => 250.46, 'conversion_rate' => 0.111016]);

    createPayment($this, $offer, 'octo', 250.46, ['partner_id' => 30])->assertOk();

    expect($this->octo[0]['total_sum'])->toBe('225.41')
        ->and($offer->fresh()->clientDiscount()['amount'])->toBe(282.0)
        ->and((float) $offer->fresh()->conversion_rate)->toBe(0.111016);
});

it('Payme из админки: ссылка и оплата на сумму со скидкой', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    $money = giveMoney(300000, ['organization_id' => V::UZ_ORG, 'currency_id' => 2]);
    $offer = discountOffer(['organization_id' => V::UZ_ORG, 'currency' => 'UZS', 'payable_currency' => 'UZS', 'grand_total' => 3000000, 'payable_total' => 3000000]);

    createPayment($this, $offer, 'payme', 3000000)->assertOk();
    createPayment($this, $offer, 'payme', 3000000)->assertOk();
    expect(base64_decode(substr($offer->fresh()->payment_link, strlen('https://payme.test/'))))->toEndWith(';a=270000000');

    $payme = app(PaymeMerchantService::class);
    $create = fn (string $id, int $amount) => $payme->handle('CreateTransaction', ['id' => str_repeat($id, 24), 'time' => now()->getTimestampMs(), 'amount' => $amount, 'account' => ['order_number' => '123456789']]);
    expect($create('a', 300000000))->toHaveKey('error');
    $create('b', 270000000);
    expect(data_get($payme->handle('PerformTransaction', ['id' => str_repeat('b', 24)]), 'result.state'))->toBe(2)
        ->and($offer->fresh()->status)->toBe('paid')
        ->and(usageStatuses($money))->toBe([$offer->id => 'used']);
});

// ---------- Оплата из CRM: замена, открытая ссылка, вебхук

it('CRM: в ответе сумма со скидкой, на странице оплаты видна скидка', function () {
    giveMoney(282);
    $result = crmCheckout();

    expect($result)->toMatchArray(['currency' => 'USD', 'sum' => 281.76, 'price_currency' => 'TJS', 'price_sum' => 2820.0, 'discount' => ['amount' => 282.0, 'currency' => 'TJS']])
        ->and(round(array_sum(array_column($result['items'], 'price')), 2))->toBe(281.76)
        ->and((float) Payment::query()->find($result['payment_id'])->sum)->toBe(281.76);
    $this->get("/payment/{$result['payment_id']}")->assertOk()->assertSee('281.76 USD')->assertSee('Скидка 282.00 TJS')->assertDontSee('по курсу');
});

it('CRM: новая оплата забирает скидку у брошенной, а по старой ссылке уже не заплатить', function () {
    $money = giveMoney(282);
    $old = crmCheckout();
    $new = crmCheckout();

    expect($new['sum'])->toBe(281.76)->and(usageStatuses($money))->toBe([$old['offer_id'] => 'released', $new['offer_id'] => 'reserved']);
    $this->post("/payment/{$old['payment_id']}/go", ['consent' => 1])->assertRedirect(url("/payment/{$old['payment_id']}"))->assertSessionHasErrors('payment');
    expect($this->octo)->toBe([]);
    $this->post("/payment/{$new['payment_id']}/go", ['consent' => 1])->assertRedirect("https://pay.octo.test/{$new['payment_id']}");
    expect($this->octo[0]['total_sum'])->toBe('281.76');
});

it('клиент уже у банка: 15 минут вторую оплату с той же скидкой не создаём', function () {
    $money = giveMoney(282);
    $first = crmCheckout();
    $this->post("/payment/{$first['payment_id']}/go", ['consent' => 1])->assertRedirect("https://pay.octo.test/{$first['payment_id']}");

    expect(fn () => crmCheckout())->toThrow(ValidationException::class, "КП №{$first['offer_id']}")
        ->and(CommercialOffer::query()->count())->toBe(1);
    expect(createPayment($this, $admin = discountOffer(), 'invoice')->assertStatus(422)->json('error'))->toContain("КП №{$first['offer_id']}", 'после 12:15');
    expect((string) $admin->fresh()->payable_total)->toBe('2820.0000')
        ->and(app(ClientDiscountService::class)->availableFor(V::TJ_ORG, 'TJS')['balance']['amount'])->toBe(282.0);

    Carbon::setTestNow('2026-12-26 12:16:00');
    expect(crmCheckout()['sum'])->toBe(281.76)->and(remaining($money))->toBe(0.0);
});

it('вебхук Octo: принимаем сумму со скидкой, полную или другую — нет, скидка списана один раз', function () {
    Event::fake([CommercialOfferPaidStatusEvent::class]);
    $money = giveMoney(282);
    $result = crmCheckout();
    $this->post("/payment/{$result['payment_id']}/go", ['consent' => 1]);
    $paid = 313.07;
    Http::swap(new Illuminate\Http\Client\Factory());
    Http::fake(['octo.test/*' => function () use (&$paid) { return Http::response(['error' => 0, 'data' => ['octo_payment_UUID' => 'u-1', 'status' => 'succeeded', 'total_sum' => $paid]]); }]);
    $hook = fn () => $this->postJson('/api/client-payment/webhook/octo', ['octo_payment_UUID' => 'u-1', 'status' => 'succeeded']);

    $hook()->assertJson(['processed' => false, 'message' => 'Amount mismatch']);
    expect(usageStatuses($money))->toBe([$result['offer_id'] => 'reserved']);
    $paid = 281.76;
    $hook()->assertJson(['processed' => true]);
    $hook()->assertJson(['processed' => false]);

    expect(usageStatuses($money))->toBe([$result['offer_id'] => 'used'])->and(remaining($money))->toBe(0.0)
        ->and(CommercialOffer::query()->find($result['offer_id'])->status)->toBe('paid')
        ->and(crmCheckout()['sum'])->toBe(313.07);
});

it('счёт из админки держит скидку: оплата из CRM её не отбирает', function () {
    $percent = givePercent(10);
    $offer = discountOffer();
    createPayment($this, $offer, 'invoice')->assertOk();

    expect(crmCheckout()['sum'])->toBe(313.07)
        ->and(usageStatuses($percent))->toBe([$offer->id => 'reserved'])
        ->and(app(ClientDiscountService::class)->availableFor(V::TJ_ORG, 'TJS'))->toBeNull();
});

it('Payme по старому КП: пока ждали, скидку забрала новая оплата — старую не проводим', function () {
    $money = giveMoney(300000, ['organization_id' => V::UZ_ORG, 'currency_id' => 2]);
    crmCheckout(V::UZ_ORG, 'payme');
    $payme = app(PaymeMerchantService::class);
    $payme->handle('CreateTransaction', ['id' => str_repeat('c', 24), 'time' => now()->getTimestampMs(), 'amount' => 270000000, 'account' => ['order_number' => '123456789']]);
    $new = crmCheckout(V::UZ_ORG, 'payme');

    expect($payme->handle('PerformTransaction', ['id' => str_repeat('c', 24)]))->toHaveKey('error')
        ->and(usageStatuses($money)[$new['offer_id']])->toBe('reserved')
        ->and(CommercialOffer::query()->where('status', 'paid')->count())->toBe(0);
});

it('скидка на всю сумму: CRM не создаёт ни КП, ни платёж на 0', function () {
    givePercent(100);

    expect(fn () => crmCheckout())->toThrow(ValidationException::class, 'платить не нужно')
        ->and(CommercialOffer::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0)->and(ClientDiscountUsage::query()->count())->toBe(0);
});

it('скидка на всю сумму в админке: платежа нет, КП ждёт подтверждения, после него скидка списана', function () {
    registryTables();
    $percent = givePercent(100);
    $offer = discountOffer();
    createPayment($this, $offer, 'octo')->assertStatus(422);

    expect(Payment::query()->count())->toBe(0)->and($this->octo)->toBe([])
        ->and($offer->fresh()->only(['status', 'payable_total', 'payment_id']))->toBe(['status' => 'pending', 'payable_total' => '0.0000', 'payment_id' => null])
        ->and($offer->offerStatuses()->sole()->payment_method)->toBe('cash');

    $status = markPaid($offer->fresh());
    app(DiscountExpensesRegistryService::class)->register($offer->fresh(), $status);
    app(ClientPaymentRegistryService::class)->register($offer->fresh(), $status);
    expect(usageStatuses($percent))->toBe([$offer->id => 'used'])
        ->and(DB::table('client_payment_registries')->count())->toBe(0) // живых денег не было
        ->and((float) DB::table('discount_expenses')->value('discount_amount'))->toBe(2820.0);
});

// ---------- Учёт

it('после оплаты: доход без скидки, баланс клиента по полной цене, скидка отдельным расходом', function () {
    registryTables();
    $money = giveMoney(282);
    $offer = discountOffer();
    createPayment($this, $offer, 'octo')->assertOk();
    $status = markPaid($offer->fresh());

    foreach ([DiscountExpensesRegistryService::class, PartnerExpensesRegistryService::class, ClientPaymentRegistryService::class, ClientBalanceRegistryService::class] as $registry) {
        app($registry)->register($offer->fresh(), $status);
    }
    app(DiscountExpensesRegistryService::class)->register($offer->fresh(), $status); // повтор вебхука

    $income = DB::table('client_payment_registries')->sole();
    $expense = DB::table('discount_expenses')->sole();
    expect([(float) $income->gross_amount, (float) $income->net_amount, (float) $income->payment_amount])->toBe([2538.0, 2538.0, 281.76])
        ->and([(int) $income->tariff_currency_id, (int) $income->payment_currency_id])->toBe([3, 1])
        ->and((float) DB::table('client_balances')->value('sum'))->toBe(2820.0)
        ->and([(float) $expense->discount_amount, (float) $expense->original_amount, (float) $expense->discount_percent, (int) $expense->currency_id])->toBe([282.0, 2820.0, 10.0, 3])
        ->and(usageStatuses($money))->toBe([$offer->id => 'used'])->and(remaining($money))->toBe(0.0);
});

it('комиссия партнёра — с оплаченной суммы, а чистый доход равен тому, что он заплатил', function () {
    registryTables();
    DB::table('partner_procents')->insert(['partner_id' => 30, 'date' => '2026-01-01', 'procent_from_tariff' => 20, 'procent_from_pack' => 10]);
    givePercent(10);
    $offer = discountOffer(['partner_id' => 30, 'payer_type' => 'partner', 'payable_total' => 2256]);
    $offer->items()->update(['partner_percent' => 20]);
    createPayment($this, $offer, 'invoice', 2256)->assertOk();
    $status = markPaid($offer->fresh());

    app(PartnerExpensesRegistryService::class)->register($offer->fresh(), $status);
    app(ClientPaymentRegistryService::class)->register($offer->fresh(), $status);

    $income = DB::table('client_payment_registries')->sole();
    expect((string) $offer->fresh()->payable_total)->toBe('2030.4000')
        ->and([(float) $income->gross_amount, (float) $income->net_amount, (float) $income->payment_amount])->toBe([2538.0, 2030.4, 2030.4])
        ->and((float) DB::table('partner_expenses')->value('partner_amount'))->toBe(507.6)
        ->and((float) DB::table('partner_expenses')->value('original_amount'))->toBe(2538.0);
});

// ---------- Отмена и правка статуса

it('КП отменили — скидка вернулась; отметить его оплаченным после новой оплаты нельзя', function () {
    $this->actingAs(User::query()->findOrFail(1));
    $percent = givePercent(10);
    $offer = discountOffer();
    createPayment($this, $offer, 'invoice')->assertOk();
    $form = ['status_date' => '2026-12-26', 'payment_method' => 'cash'];

    $this->post(route('application.status.store', $offer), $form + ['status' => 'canceled'])->assertSessionHasNoErrors();
    expect(usageStatuses($percent))->toBe([$offer->id => 'released']);

    $next = discountOffer();
    createPayment($this, $next, 'invoice')->assertOk();
    expect((string) $next->fresh()->payable_total)->toBe('2538.0000');

    $this->post(route('application.status.store', $offer), $form + ['status' => 'paid'])->assertSessionHasErrors('status');
    expect($offer->fresh()->status)->toBe('canceled')->and(usageStatuses($percent)[$next->id])->toBe('reserved');
});

it('оплату исправили задним числом: скидка снова в резерве, повторное «Оплачено» не тратит её дважды', function () {
    Event::fake();
    registryTables();
    Schema::create('organization_connection_statuses', function ($t) { $t->id(); $t->unsignedBigInteger('commercial_offer_id')->nullable(); $t->date('status_date')->nullable(); });
    Schema::create('implementation_currency_registries', function ($t) { $t->id(); $t->unsignedBigInteger('commercial_offer_id')->nullable(); });
    $this->mock(AiSubscriptionRegistryService::class)->shouldReceive('reverse');
    $this->actingAs(User::query()->findOrFail(1));
    $money = giveMoney(1000);
    $offer = discountOffer();
    createPayment($this, $offer, 'invoice')->assertOk();
    $status = markPaid($offer->fresh());
    app(DiscountExpensesRegistryService::class)->register($offer->fresh(), $status);
    $edit = fn (string $to) => $this->post(route('application.status.update', $status), ['status' => $to, 'status_date' => '2026-12-26', 'payment_method' => 'cash'])->assertRedirect()->assertSessionHasNoErrors();

    $edit('pending');
    expect(usageStatuses($money))->toBe([$offer->id => 'reserved'])->and(DB::table('discount_expenses')->count())->toBe(0);
    $edit('paid');
    app(DiscountExpensesRegistryService::class)->register($offer->fresh(), $status->fresh());
    expect(usageStatuses($money))->toBe([$offer->id => 'used'])->and(remaining($money))->toBe(0.0);
    $edit('canceled');
    expect(usageStatuses($money))->toBe([$offer->id => 'released'])->and(remaining($money))->toBe(1000.0);
});

it('КП пересохранили: резерв снят, пометки о скидке в КП нет', function () {
    $percent = givePercent(10);
    $offer = discountOffer(['snapshot' => ['implementation' => ['enabled' => true]]]);
    app(ClientDiscountService::class)->apply($offer);
    expect($offer->clientDiscount()['payable'])->toBe(2538.0);

    app(ClientDiscountService::class)->forget($offer);

    expect($offer->snapshot)->toBe(['implementation' => ['enabled' => true]])->and(usageStatuses($percent))->toBe([$offer->id => 'released']);
});

it('деньги пришли по КП, чью скидку уже потратили: оплату принимаем, перерасход виден', function () {
    $money = giveMoney(282);
    $old = CommercialOffer::query()->find(crmCheckout()['offer_id']);
    crmCheckout();

    app(ClientDiscountService::class)->settle($old);

    expect(usageStatuses($money))->toBe([$old->id => 'used', $old->id + 1 => 'reserved'])->and(remaining($money))->toBe(0.0);
});

// ---------- Счёт на продление из Customer Success

function csRenewal(array &$captured): CsRenewalInvoiceService
{
    $service = (new App\Models\ConnectedClientServices())->forceFill(['tariff_id' => V::STANDART, 'quantity' => 1, 'service_total_amount' => 470, 'offer_currency_id' => 3]);
    $service->setRelation('tariff', App\Models\Tariff::query()->find(V::STANDART));
    $subscriptions = Mockery::mock(App\Services\Cs\CsSubscriptionService::class);
    $subscriptions->shouldReceive('resolveServices')->andReturn(['ctx' => ['paid_until' => null], 'organization' => App\Models\Organization::query()->find(V::TJ_ORG), 'services' => collect([$service])]);
    $provider = Mockery::mock(App\Services\Payment\InvoiceProvider::class);
    $provider->shouldReceive('createFromLines')->andReturnUsing(function ($org, $currency, $email, array $lines) use (&$captured) {
        $captured['lines'] = $lines;

        return (new App\Models\Invoice())->forceFill(['id' => 5]);
    });
    $store = Mockery::mock(App\Services\Cs\CsRenewalRequestStore::class);
    $store->shouldReceive('find')->andReturn(null);
    $store->shouldReceive('insert')->andReturnUsing(function (array $row) use (&$captured) { $captured['row'] = $row; });

    return new CsRenewalInvoiceService($subscriptions, $provider, app(PaymeMerchantService::class), app(App\Services\Payment\ClickAdvancedShopService::class), $store, Mockery::mock(App\Services\CommercialOffers\CrmExtraUserPricing::class));
}

it('счёт CS на продление: без скидки прежний, со скидкой меньше, КП по полной цене', function () {
    Illuminate\Support\Facades\Queue::fake();
    $client = App\Models\Client::query()->find(10);
    $captured = [];
    csRenewal($captured)->issue($client, 6, 'key-1', 'cs');
    expect(array_sum(array_column($captured['lines'], 'price')))->toBe(2820.0)
        ->and((string) CommercialOffer::query()->find($captured['row']['commercial_offer_id'])->payable_total)->toBe('2820.0000');

    $percent = givePercent(10);
    csRenewal($captured)->issue($client, 6, 'key-2', 'cs');
    $offer = CommercialOffer::query()->find($captured['row']['commercial_offer_id']);
    expect((float) array_sum(array_column($captured['lines'], 'price')))->toBe(2538.0)
        ->and($offer->only(['grand_total', 'payable_total', 'request_type']))->toBe(['grand_total' => '2820.0000', 'payable_total' => '2538.0000', 'request_type' => 'renewal_no_changes'])
        ->and(usageStatuses($percent))->toBe([$offer->id => 'reserved']);

    givePercent(100);
    expect(fn () => csRenewal($captured)->issue($client, 6, 'key-3', 'cs'))->toThrow(CsRenewalException::class, 'счёт не нужен')
        ->and(CommercialOffer::query()->count())->toBe(2);
});

it('услуга из CS: ссылка со скидкой, и оплата клиента в CRM эту скидку не забирает', function () {
    DB::table('connected_client_services')->insert(['client_id' => V::TJ_ORG, 'tariff_id' => V::STANDART, 'quantity' => 1, 'service_total_amount' => 470, 'offer_currency_id' => 3, 'status' => true]);
    $percent = givePercent(10);
    $result = app(SiteOfferCheckoutService::class)->extraServices(['organization_id' => V::TJ_ORG, 'payment_type' => 'visa', 'period_months' => 6, 'services' => [['id' => V::PACK, 'quantity' => 3]]], false);
    $offer = CommercialOffer::query()->find($result['offer_id']);
    $shape = App\Services\Cs\CsServiceConnectionService::shape($offer, (object) ['client_id' => 10, 'payment_id' => $result['payment_id'], 'payment_type' => 'visa', 'payment_url' => null, 'comment' => null]);

    expect($result['discount']['amount'])->toBe(round((float) $offer->grand_total * 0.1, 2))
        ->and((float) $shape['amount'])->toBe($result['sum'])
        ->and($shape['discount']['currency'])->toBe('USD')
        ->and(round((float) array_sum(array_column($shape['items'], 'amount')) - (float) $shape['discount']['amount'], 2))->toEqualWithDelta($result['sum'], 0.01);

    expect(crmCheckout())->not->toHaveKey('discount')->and(usageStatuses($percent))->toBe([$offer->id => 'reserved']);
});

// ---------- Раздел в админке

it('раздел: создание, валюта из страны клиента, список, поиск и отмена остатка', function () {
    Schema::table('clients', fn ($t) => $t->string('sub_domain')->nullable());
    DB::table('clients')->where('id', 10)->update(['sub_domain' => 'fingroup-tj']);
    $this->actingAs(User::query()->findOrFail(1));

    $this->getJson(route('client-discounts.organizations', ['search' => 'fingroup']))->assertOk()
        ->assertExactJson(['data' => [['id' => V::TJ_ORG, 'name' => 'Орг TJ', 'order_number' => '987654321', 'sub_domain' => 'fingroup-tj', 'currency' => 'TJS']]]);
    $this->post(route('client-discounts.store'), ['organization_id' => V::TJ_ORG, 'type' => 'amount', 'amount' => '500.50', 'percent' => '7', 'is_reusable' => '1', 'starts_on' => '2026-12-26', 'comment' => 'Обещали'])->assertSessionHasNoErrors();
    $discount = ClientDiscount::query()->sole();
    expect($discount->only(['amount', 'currency_id', 'percent', 'is_reusable', 'author_id']))->toBe(['amount' => '500.5000', 'currency_id' => 3, 'percent' => null, 'is_reusable' => false, 'author_id' => 1]);

    createPayment($this, discountOffer(['grand_total' => 300, 'payable_total' => 1000]), 'cash', 1000);
    $this->get(route('client-discounts.index', ['search' => 'fingroup']))->assertOk()->assertSee('Орг TJ')->assertSee('500,50 TJS')->assertSee('200,50 TJS')->assertSee('ждёт оплаты')->assertSee('Обещали');
    $this->get(route('client-discounts.index', ['search' => 'нет такого']))->assertOk()->assertSee('Скидок у такого клиента нет');

    $this->patch(route('client-discounts.cancel', $discount))->assertSessionHasNoErrors();
    $this->patch(route('client-discounts.cancel', $discount))->assertSessionHasErrors('discount');
    expect($discount->fresh()->canceled_by)->toBe(1)->and($discount->fresh()->statusCode())->toBe('canceled')
        ->and($discount->usages()->value('status'))->toBe('reserved'); // созданная оплата со скидкой остаётся
});

it('раздел: неверные значения не проходят, партнёра не пускаем', function (array $data, string $field) {
    $this->actingAs(User::query()->findOrFail(1));
    $this->post(route('client-discounts.store'), $data + ['organization_id' => V::TJ_ORG, 'type' => 'percent', 'percent' => 10, 'starts_on' => '2026-12-26'])->assertSessionHasErrors($field);
    expect(ClientDiscount::query()->count())->toBe(0);

    $this->actingAs(User::query()->findOrFail(30));
    expect($this->get(route('client-discounts.index'))->status())->not->toBe(200)
        ->and($this->getJson(route('client-discounts.organizations', ['search' => 'Орг']))->status())->not->toBe(200);
})->with([
    'процент 0' => [['percent' => 0], 'percent'],
    'процент больше 100' => [['percent' => 100.01], 'percent'],
    'сумма 0' => [['type' => 'amount', 'amount' => 0], 'amount'],
    'нет клиента' => [['organization_id' => 999], 'organization_id'],
    'срок раньше даты' => [['expires_on' => '2026-12-25'], 'expires_on'],
]);

it('окно оплаты в генераторе и статус для CRM показывают скидку и ничего не резервируют', function () {
    givePercent(10, ['expires_on' => '2027-01-31']);
    giveMoney(500, ['expires_on' => '2027-02-28']);
    $offer = discountOffer();
    $this->actingAs(User::query()->findOrFail(1));

    $this->getJson(route('client-discounts.offer', $offer))->assertOk()
        ->assertExactJson(['discount' => ['amount' => 782, 'currency' => 'TJS', 'payable' => 2038, 'payable_before' => 2820, 'payable_currency' => 'TJS']]);
    expect(app(ClientDiscountService::class)->availableFor(V::TJ_ORG, 'TJS'))->toBe([
        'percent' => ['value' => 10.0, 'once' => true, 'expires_on' => '2027-01-31'],
        'balance' => ['amount' => 500.0, 'currency' => 'TJS', 'expires_on' => '2027-02-28'],
    ])->and(ClientDiscountUsage::query()->count())->toBe(0);
});
