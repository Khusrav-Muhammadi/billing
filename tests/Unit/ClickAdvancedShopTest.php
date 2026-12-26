<?php

use App\Events\CommercialOfferPaidStatusEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config()->set('database.default', 'sqlite');
    config()->set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');

    Schema::create('currencies', function (Blueprint $table) {
        $table->id();
        $table->string('symbol_code');
    });
    Schema::create('countries', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('currency_id');
    });
    Schema::create('clients', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('country_id');
        $table->boolean('is_active')->default(false);
        $table->boolean('is_demo')->default(true);
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->timestamps();
    });
    Schema::create('organizations', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('legal_name')->nullable();
        $table->string('INN')->nullable();
        $table->string('phone')->nullable();
        $table->string('order_number', 9)->nullable();
        $table->unsignedBigInteger('client_id');
    });
    Schema::create('tariffs', function (Blueprint $table) {
        $table->id();
        $table->boolean('is_tariff');
        $table->boolean('is_extra_user');
        $table->boolean('is_external');
    });
    Schema::create('connected_client_services', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('client_id');
        $table->unsignedBigInteger('tariff_id');
        $table->boolean('status');
        $table->dateTime('date');
        $table->dateTime('deactivated_at')->nullable();
        $table->unsignedBigInteger('offer_currency_id')->nullable();
        $table->unsignedBigInteger('payable_currency_id')->nullable();
    });
    Schema::create('client_balances', function (Blueprint $table) {
        $table->id();
        $table->dateTime('date')->nullable();
        $table->unsignedBigInteger('organization_id');
        $table->decimal('sum', 20, 4);
        $table->unsignedBigInteger('currency_id')->nullable();
        $table->string('type', 16);
        $table->timestamps();
    });

    Schema::create('commercial_offers', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id')->nullable();
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->unsignedBigInteger('payment_id')->nullable();
        $table->string('status')->nullable();
        $table->string('request_type')->nullable();
        $table->timestamp('saved_at')->nullable();
        $table->date('status_date')->nullable();
        $table->string('payable_currency')->nullable();
        $table->decimal('payable_total', 20, 4)->default(0);
        $table->string('client_name')->nullable();
        $table->string('client_phone')->nullable();
        $table->string('client_email')->nullable();
        $table->timestamps();
    });
    Schema::create('commercial_offer_statuses', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('commercial_offer_id');
        $table->string('status');
        $table->date('status_date')->nullable();
        $table->string('payment_method')->nullable();
        $table->unsignedBigInteger('account_id')->nullable();
        $table->string('payment_order_number')->nullable();
        $table->unsignedBigInteger('author_id')->nullable();
        $table->timestamps();
    });
    Schema::create('payments', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('phone');
        $table->string('email');
        $table->decimal('sum', 20, 4);
        $table->string('payment_type');
        $table->string('transaction_id')->nullable();
        $table->string('provider_status')->nullable();
        $table->timestamp('paid_at')->nullable();
        $table->unsignedBigInteger('commercial_offer_id')->nullable();
        $table->timestamps();
    });
    Schema::create('payment_items', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('payment_id');
        $table->string('service_name');
        $table->decimal('price', 20, 4);
        $table->timestamps();
    });

    $migration = require base_path('database/migrations/2026_10_17_000000_create_click_balance_payments_table.php');
    $migration->up();
    (require base_path('database/migrations/2026_12_03_140000_add_offer_to_click_balance_payments.php'))->up();

    DB::table('currencies')->insert([
        ['id' => 1, 'symbol_code' => 'UZS'],
        ['id' => 2, 'symbol_code' => 'USD'],
    ]);
    DB::table('countries')->insert([
        ['id' => 1, 'currency_id' => 1],
        ['id' => 2, 'currency_id' => 2],
    ]);
    DB::table('clients')->insert([
        ['id' => 1, 'country_id' => 1],
        ['id' => 2, 'country_id' => 2],
    ]);
    DB::table('organizations')->insert([
        ['id' => 42, 'name' => 'Пример', 'legal_name' => 'ООО «Пример»', 'INN' => '123456789', 'phone' => '+998 90 123 45 67', 'order_number' => '000000042', 'client_id' => 1],
        ['id' => 43, 'name' => 'Организация 43', 'legal_name' => null, 'INN' => null, 'phone' => null, 'order_number' => null, 'client_id' => 1],
        ['id' => 44, 'name' => 'Организация 44', 'legal_name' => null, 'INN' => null, 'phone' => null, 'order_number' => '000000044', 'client_id' => 2],
    ]);
    DB::table('tariffs')->insert(['id' => 1, 'is_tariff' => true, 'is_extra_user' => false, 'is_external' => false]);
    DB::table('connected_client_services')->insert([
        ['client_id' => 42, 'tariff_id' => 1, 'status' => true, 'date' => now()->subDay(), 'offer_currency_id' => 1],
        ['client_id' => 43, 'tariff_id' => 1, 'status' => true, 'date' => now()->subDay(), 'offer_currency_id' => 1],
        ['client_id' => 44, 'tariff_id' => 1, 'status' => true, 'date' => now()->subDay(), 'offer_currency_id' => 2],
    ]);
    DB::table('commercial_offers')->insert([
        [
            'id' => 7,
            'organization_id' => 42,
            'status' => 'draft',
            'request_type' => 'connection',
            'saved_at' => now(),
            'payable_currency' => 'UZS',
            'payable_total' => 1000000,
            'client_name' => 'Пример',
            'client_phone' => '998901234567',
            'client_email' => 'client@example.com',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'id' => 8,
            'organization_id' => 44,
            'status' => 'draft',
            'request_type' => 'connection',
            'saved_at' => now(),
            'payable_currency' => 'USD',
            'payable_total' => 1000000,
            'client_name' => 'Организация 44',
            'client_phone' => null,
            'client_email' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);
    Event::fake([CommercialOfferPaidStatusEvent::class]);

    config()->set('services.click_advanced.service_id', '123');
    config()->set('services.click_advanced.secret_key', 'test-click-secret');
    config()->set('services.click_advanced.merchant_id', '41042');
    config()->set('services.click_advanced.merchant_user_id', '57129');
    config()->set('services.sham.crm_token', 'test-billing-crm-token');
    test()->withHeaders(['Authorization' => 'Basic ' . base64_encode('123:test-billing-crm-token')]);
});

function clickAdvancedPayload(int $action, int $paydocId, int $attemptId, array $params, ?string $prepareId = null, ?int $error = null): array
{
    $signTime = '2026-10-17 10:00:00';
    $payload = [
        'action' => $action,
        'click_paydoc_id' => $paydocId,
        'attempt_trans_id' => $attemptId,
        'service_id' => 123,
        'params' => $params,
        'sign_time' => $signTime,
    ];
    if ($prepareId !== null) {
        $payload['merchant_prepare_id'] = $prepareId;
    }
    if ($error !== null) {
        $payload['error'] = $error;
    }
    $payload['sign_string'] = md5($paydocId . $attemptId . '123test-click-secret'
        . implode('', array_map('strval', array_values($params))) . $action . $signTime);

    return $payload;
}

it('returns a CLICK payment link for the exact organization account', function () {
    config()->set('services.click_advanced.return_url', 'https://crm.shamcrm.com/payment/result?source=click');

    $this->getJson('/api/click/balance-checkout/000000042')->assertUnauthorized();

    $result = $this->withHeaders(['X-Service-Token' => 'test-billing-crm-token'])
        ->getJson('/api/click/balance-checkout/000000042')
        ->assertOk()->assertJsonPath('account', '000000042')->assertJsonPath('amount', 1000000)
        ->json();

    $url = parse_url($result['checkout_url']);
    parse_str($url['query'], $params);
    expect($url['scheme'])->toBe('https')
        ->and($url['host'])->toBe('my.click.uz')
        ->and($url['path'])->toBe('/services/pay/')
        ->and($params)->toBe([
            'service_id' => '123',
            'merchant_id' => '41042',
            'amount' => '1000000.00',
            'transaction_param' => '000000042',
            'return_url' => 'https://crm.shamcrm.com/payment/result?source=click',
        ]);

    $this->getJson('/api/click/balance-checkout/42')->assertNotFound();

    DB::table('organizations')->where('id', 42)->update(['order_number' => '17813530274434']);
    config()->set('services.click_advanced.return_url', null);
    $longAccountUrl = $this->getJson('/api/click/balance-checkout/17813530274434')
        ->assertOk()->json('checkout_url');
    parse_str(parse_url($longAccountUrl, PHP_URL_QUERY), $longAccountParams);
    expect($longAccountParams['transaction_param'])->toBe('17813530274434')
        ->and($longAccountParams)->not->toHaveKey('return_url');

    config()->set('services.click_advanced.merchant_id', '');
    $this->getJson('/api/click/balance-checkout/17813530274434')->assertServiceUnavailable();
});

it('creates a Click invoice for the organization phone using Merchant API Auth', function () {
    Http::fake(['api.click.uz/*' => Http::response(['error_code' => 0, 'invoice_id' => 789], 200)]);

    $this->withHeaders(['X-Service-Token' => ''])->postJson('/api/click/invoice', ['order_number' => '000000042'])
        ->assertUnauthorized();
    Http::assertNothingSent();

    $result = $this->withHeaders(['X-Service-Token' => 'test-billing-crm-token'])
        ->postJson('/api/click/invoice', ['order_number' => '000000042'])
        ->assertCreated()->assertJsonPath('invoice_id', '789')
        ->assertJsonPath('account', '000000042')->assertJsonPath('amount', 1000000)
        ->json();

    Http::assertSent(function ($request) use ($result): bool {
        $auth = explode(':', $request->header('Auth')[0] ?? '');

        return $request->method() === 'POST'
            && $request->url() === 'https://api.click.uz/v2/merchant/invoice/create'
            && $request['service_id'] === 123
            && $request['amount'] === 1000000
            && $request['phone_number'] === '998901234567'
            && $request['merchant_trans_id'] === $result['merchant_trans_id']
            && str_starts_with($result['merchant_trans_id'], '000000042-')
            && count($auth) === 3 && $auth[0] === '57129'
            && ctype_digit($auth[2])
            && $auth[1] === sha1($auth[2] . 'test-click-secret');
    });
});

it('does not request a Click invoice for an invalid account or phone', function () {
    Http::fake();
    $this->withHeaders(['X-Service-Token' => 'test-billing-crm-token'])
        ->postJson('/api/click/invoice', ['order_number' => 'missing'])->assertNotFound();

    DB::table('organizations')->where('id', 42)->update(['phone' => '123']);
    $this->postJson('/api/click/invoice', ['order_number' => '000000042'])->assertUnprocessable();
    Http::assertNothingSent();
});

it('does not report a Click provider rejection as an issued invoice', function () {
    Http::fake(['api.click.uz/*' => Http::response(['error_code' => -1, 'error_note' => 'Rejected'], 200)]);
    $this->withHeaders(['X-Service-Token' => 'test-billing-crm-token'])
        ->postJson('/api/click/invoice', ['order_number' => '000000042'])->assertStatus(502);
});

it('requires Basic Auth with the CLICK service ID and billing CRM token', function () {
    $payload = ['service_id' => 123, 'action' => 0, 'params' => ['account' => '42']];

    $this->withHeaders(['Authorization' => ''])->postJson('/api/click/advanced-shop', $payload)
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Basic realm="CLICK Advanced Shop"');
    $this->withHeaders(['Authorization' => 'Basic ' . base64_encode('123:wrong-token')])
        ->postJson('/api/click/advanced-shop', $payload)
        ->assertUnauthorized();
    $this->withHeaders(['Authorization' => 'Basic ' . base64_encode('999:test-billing-crm-token')])
        ->postJson('/api/click/advanced-shop', $payload)
        ->assertUnauthorized();
    $this->withToken('test-billing-crm-token')->postJson('/api/click/advanced-shop', $payload)
        ->assertUnauthorized();

    config()->set('services.sham.crm_token', '');
    $this->withHeaders(['Authorization' => 'Basic ' . base64_encode('123:test-billing-crm-token')])
        ->postJson('/api/click/advanced-shop', $payload)
        ->assertServiceUnavailable();
});

it('uses a separate CLICK callback password instead of the billing CRM token once it is configured', function () {
    $payload = ['service_id' => 123, 'action' => 0, 'params' => ['account' => '000000042']];
    config()->set('services.click_advanced.callback_password', 'click-callback-password');

    $this->withHeaders(['Authorization' => 'Basic ' . base64_encode('123:test-billing-crm-token')])
        ->postJson('/api/click/advanced-shop', $payload)
        ->assertUnauthorized();
    $this->withHeaders(['Authorization' => 'Basic ' . base64_encode('123:click-callback-password')])
        ->postJson('/api/click/advanced-shop', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0);
});

it('looks up the exact order number without padding or falling back to organization ID', function () {
    $this->postJson('/api/click/advanced-shop', [
        'service_id' => 123, 'action' => 0, 'params' => ['account' => '000000042'],
    ])->assertOk()->assertJsonPath('error', 0)
        ->assertJsonPath('params.account', '000000042')
        ->assertJsonPath('params.amount', 1000000)
        ->assertJsonPath('params.organization_name', 'ООО «Пример»')
        ->assertJsonPath('params.TIN', '123456789');

    DB::table('organizations')->where('id', 42)->update(['legal_name' => null]);
    $this->postJson('/api/click/advanced-shop', [
        'service_id' => 123, 'action' => 0, 'params' => ['account' => '000000042'],
    ])->assertOk()->assertJsonPath('params.organization_name', 'Пример');

    foreach (['42', '43', '99', '44'] as $account) {
        $this->postJson('/api/click/advanced-shop', [
            'service_id' => 123, 'action' => 0, 'params' => ['account' => $account],
        ])->assertOk()->assertJsonPath('error', -5);
    }

    $this->postJson('/api/click/advanced-shop', [
        'service_id' => 999, 'action' => 0, 'params' => ['account' => '42'],
    ])->assertOk()->assertJsonPath('error', -8);
});

it('rejects invalid payment callbacks without creating payments or balance entries', function () {
    $params = ['amount' => 1000000, 'account' => '000000042'];

    $badSignature = clickAdvancedPayload(1, 101, 1, $params);
    $badSignature['sign_string'] = str_repeat('0', 32);
    $this->postJson('/api/click/advanced-shop', $badSignature)->assertJsonPath('error', -1);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 102, 1,
        ['amount' => 1000000, 'account' => '000000044']))->assertJsonPath('error', -5);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 103, 1,
        ['amount' => 0, 'account' => '000000042']))->assertJsonPath('error', -2);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 105, 1,
        ['amount' => 999999, 'account' => '000000042']))->assertJsonPath('error', -2);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 106, 1,
        ['amount' => 999999, 'account' => '000000042'], '1', 0))->assertJsonPath('error', -6);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 104, 1, $params))
        ->assertJsonPath('error', -8);

    expect(DB::table('click_balance_payments')->count())->toBe(0)
        ->and(DB::table('client_balances')->count())->toBe(0);
});

it('prepares idempotently and confirms once without balance writes', function () {
    config()->set('app.env', 'production');
    $params = ['amount' => 1000000, 'account' => '000000042'];
    $prepare = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 1, $params))
        ->assertOk()->assertJsonPath('error', 0)
        ->assertJsonPath('click_paydoc_id', 100)
        ->assertJsonPath('attempt_trans_id', 1)
        ->assertJsonPath('params.account', '000000042')->json();

    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 1, $params))
        ->assertJsonPath('merchant_prepare_id', $prepare['merchant_prepare_id']);

    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 3,
        ['amount' => 1000001, 'account' => '000000042']))->assertJsonPath('error', -2);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 3,
        ['amount' => 1000000, 'account' => '000000043']))->assertJsonPath('error', -5);

    $second = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 2, $params))
        ->assertJsonPath('error', 0)->json();

    $confirm = clickAdvancedPayload(2, 100, 1, $params, $prepare['merchant_prepare_id']);
    $this->postJson('/api/click/advanced-shop', $confirm)
        ->assertOk()->assertJsonPath('error', 0)
        ->assertJsonPath('merchant_confirm_id', $prepare['merchant_prepare_id']);
    $this->postJson('/api/click/advanced-shop', $confirm)
        ->assertJsonPath('error', 0)
        ->assertJsonPath('merchant_confirm_id', $prepare['merchant_prepare_id']);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 1, $params))
        ->assertJsonPath('merchant_prepare_id', $prepare['merchant_prepare_id']);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 100, 2, $params, $second['merchant_prepare_id']))
        ->assertJsonPath('error', -4);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 2, $params))
        ->assertJsonPath('error', -4);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 100, 3, $params))
        ->assertJsonPath('error', -4);

    expect(DB::table('client_balances')->count())->toBe(0)
        ->and(DB::table('click_balance_payments')->where('status', 'paid')->count())->toBe(1)
        ->and(DB::table('click_balance_payments')->where('status', 'prepared')->count())->toBe(1)
        ->and(DB::table('click_balance_payments')->where('status', 'paid')->value('paid_paydoc_id'))->toBe(100)
        ->and(DB::table('click_balance_payments')->where('status', 'paid')->value('commercial_offer_id'))->toBe(7)
        ->and(DB::table('click_balance_payments')->where('status', 'paid')->value('income_balance_id'))->toBeNull()
        ->and(DB::table('commercial_offers')->where('id', 7)->value('status'))->toBe('paid')
        ->and(DB::table('payments')->where('payment_type', 'click')->count())->toBe(1)
        ->and((int) DB::table('clients')->where('id', 1)->value('is_active'))->toBe(1);
    Event::assertDispatchedTimes(CommercialOfferPaidStatusEvent::class, 1);
});

it('rejects a repeated Prepare when the commercial offer amount has changed', function () {
    $account = '000000042';
    $original = ['account' => $account, 'amount' => 1000000];
    $prepare = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 110, 1, $original))
        ->assertJsonPath('error', 0)->json();

    DB::table('commercial_offers')->where('id', 7)->update(['payable_total' => 1250000]);

    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 110, 1, $original))
        ->assertJsonPath('error', -2);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 111, 1, $original))
        ->assertJsonPath('error', -2);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 110, 1,
        ['account' => $account, 'amount' => 1250000]))->assertJsonPath('error', -2);

    expect(DB::table('click_balance_payments')->count())->toBe(1)
        ->and(DB::table('click_balance_payments')->value('status'))->toBe('prepared')
        ->and(DB::table('click_balance_payments')->value('id'))->toBe((int) $prepare['merchant_prepare_id']);

    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 112, 1,
        ['account' => $account, 'amount' => 1250000]))->assertJsonPath('error', 0);
});

it('keeps a prepared long account when its tariff becomes inactive before Confirm', function () {
    DB::table('organizations')->insert([
        'id' => 45, 'name' => 'Организация 45', 'legal_name' => null,
        'INN' => null, 'order_number' => '17418416944265', 'client_id' => 1,
    ]);
    DB::table('connected_client_services')->insert([
        'client_id' => 45, 'tariff_id' => 1, 'status' => true,
        'date' => now()->subDay(), 'offer_currency_id' => 1,
    ]);
    DB::table('commercial_offers')->insert([
        'id' => 9,
        'organization_id' => 45,
        'status' => 'draft',
        'request_type' => 'connection',
        'saved_at' => now(),
        'payable_currency' => 'UZS',
        'payable_total' => 1000000,
        'client_name' => 'Организация 45',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $params = ['account' => '17418416944265', 'amount' => 1000000];
    $prepare = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 105, 1, $params))
        ->assertJsonPath('error', 0)->json();

    DB::table('connected_client_services')->where('client_id', 45)->update(['status' => false]);

    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 105, 1, $params, $prepare['merchant_prepare_id']))
        ->assertJsonPath('error', 0);

    expect(DB::table('click_balance_payments')->value('account'))->toBe('17418416944265')
        ->and(DB::table('click_balance_payments')->value('status'))->toBe('paid')
        ->and(DB::table('commercial_offers')->where('id', 9)->value('status'))->toBe('paid')
        ->and(DB::table('client_balances')->count())->toBe(0);
});

it('rejects bad signatures, changed amounts, and cancelled payments', function () {
    $params = ['account' => '000000042', 'amount' => 1000000];
    $bad = clickAdvancedPayload(1, 101, 1, $params);
    $bad['sign_string'] = str_repeat('0', 32);
    $this->postJson('/api/click/advanced-shop', $bad)->assertJsonPath('error', -1);

    $prepare = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 101, 1, $params))
        ->assertJsonPath('error', 0)->json();
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 101, 1,
        ['account' => '000000042', 'amount' => 1000001], $prepare['merchant_prepare_id']))
        ->assertJsonPath('error', -2);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 101, 1,
        $params, '999'))->assertJsonPath('error', -6);

    $cancel = clickAdvancedPayload(2, 101, 1, $params, $prepare['merchant_prepare_id'], -1);
    $this->postJson('/api/click/advanced-shop', $cancel)->assertJsonPath('error', -9);
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 101, 1, $params, $prepare['merchant_prepare_id']))
        ->assertJsonPath('error', -9);
    expect(DB::table('client_balances')->count())->toBe(0)
        ->and(DB::table('click_balance_payments')->value('status'))->toBe('cancelled');
});

it('logs Confirm without crediting or reversing the balance', function () {
    Log::spy();
    $params = ['account' => '000000042', 'amount' => 1000000];
    $prepare = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 102, 1, $params))
        ->assertJsonPath('error', 0)->json();
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 102, 1, $params, $prepare['merchant_prepare_id']))
        ->assertJsonPath('error', 0);
    expect(DB::table('click_balance_payments')->value('status'))->toBe('paid')
        ->and(DB::table('client_balances')->count())->toBe(0);

    $cancel = clickAdvancedPayload(2, 102, 1, $params, $prepare['merchant_prepare_id'], -1);
    $this->postJson('/api/click/advanced-shop', $cancel)->assertJsonPath('error', -4);
    $this->postJson('/api/click/advanced-shop', $cancel)->assertJsonPath('error', -4);

    expect(DB::table('client_balances')->count())->toBe(0)
        ->and(DB::table('click_balance_payments')->value('status'))->toBe('paid')
        ->and(DB::table('commercial_offers')->where('id', 7)->value('status'))->toBe('paid')
        ->and(DB::table('click_balance_payments')->value('provider_error'))->toBeNull()
        ->and(DB::table('click_balance_payments')->value('income_balance_id'))->toBeNull()
        ->and(DB::table('click_balance_payments')->value('reversal_balance_id'))->toBeNull();
    Log::shouldHaveReceived('info')->times(3)->with('CLICK Advanced Shop Confirm received', Mockery::on(
        fn (array $context): bool => $context['click_paydoc_id'] === 102
            && $context['merchant_prepare_id'] === $prepare['merchant_prepare_id']
            && $context['account'] === '000000042'
            && $context['amount'] === '1000000.00'
    ));
});

it('does not require the balance ledger to process a prepared Confirm', function () {
    $params = ['account' => '000000042', 'amount' => 1000000];
    $prepare = $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 103, 1, $params))
        ->assertJsonPath('error', 0)->json();

    Schema::drop('client_balances');
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(2, 103, 1, $params, $prepare['merchant_prepare_id']))
        ->assertJsonPath('error', 0);

    expect(DB::table('click_balance_payments')->value('status'))->toBe('paid')
        ->and(DB::table('click_balance_payments')->value('paid_paydoc_id'))->toBe(103);
});

it('rejects payment actions without a CLICK secret key', function () {
    config()->set('services.click_advanced.secret_key', '');
    $this->postJson('/api/click/advanced-shop', clickAdvancedPayload(1, 104, 1,
        ['account' => '42', 'amount' => 10]))->assertJsonPath('error', -7);

    expect(DB::table('click_balance_payments')->count())->toBe(0);
});

it('does not claim to support Check or Compare before those methods are implemented', function () {
    foreach ([3, 4] as $action) {
        $this->postJson('/api/click/advanced-shop', [
            'service_id' => 123, 'action' => $action,
        ])->assertOk()->assertJsonPath('error', -3);
    }
});
