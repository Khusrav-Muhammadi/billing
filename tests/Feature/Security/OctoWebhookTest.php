<?php

use App\Models\Payment;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * POST /api/client-payment/webhook/octo: статус и сумма берутся из запроса в Octo,
 * платёж ищется только по octo_payment_UUID.
 */

const OCTO_TEST_STATUS_URL = 'https://octo.test/prepare_payment';

beforeEach(function () {
    config([
        'payments.octobank.shop_id' => 777,
        'payments.octobank.shop_secret' => 'shop-secret',
        'payments.octobank.status_url' => OCTO_TEST_STATUS_URL,
        'payments.octobank.unique_key' => null,
    ]);

    $this->payment = Payment::query()->create([
        'name' => 'Client',
        'phone' => '998901234567',
        'email' => 'client@example.com',
        'sum' => '100.0000',
        'payment_type' => 'octo',
        'transaction_id' => 'octo-uuid-1',
    ]);
});

function fakeOctoStatus(Payment $payment, string $status, array $override = []): void
{
    Http::fake([
        OCTO_TEST_STATUS_URL => Http::response(['error' => 0, 'data' => array_merge([
            'shop_transaction_id' => (string) $payment->id,
            'octo_payment_UUID' => 'octo-uuid-1',
            'status' => $status,
            'total_sum' => 100,
        ], $override)]),
    ]);
}

function octoNotification(Payment $payment, array $override = []): array
{
    return array_merge([
        'shop_transaction_id' => (string) $payment->id,
        'octo_payment_UUID' => 'octo-uuid-1',
        'status' => 'succeeded',
        'total_sum' => 100,
    ], $override);
}

test('forged succeeded notification does not mark the payment paid', function () {
    fakeOctoStatus($this->payment, 'created');

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))
        ->assertOk()
        ->assertJson(['processed' => false]);

    $this->payment->refresh();
    expect($this->payment->paid_at)->toBeNull()
        ->and($this->payment->provider_status)->toBe('created');

    Http::assertSent(fn (HttpRequest $r) => $r->url() === OCTO_TEST_STATUS_URL
        && $r['shop_transaction_id'] === (string) $this->payment->id
        && $r['octo_secret'] === 'shop-secret'
        && $r['octo_shop_id'] === 777);
});

test('genuine notification confirmed by Octo marks the payment paid', function () {
    fakeOctoStatus($this->payment, 'succeeded');

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))->assertOk();

    $this->payment->refresh();
    expect($this->payment->paid_at)->not->toBeNull()
        ->and($this->payment->provider_status)->toBe('succeeded');
});

test('repeated notification is idempotent', function () {
    fakeOctoStatus($this->payment, 'succeeded');

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))->assertOk();
    $paidAt = $this->payment->fresh()->paid_at;

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))
        ->assertOk()
        ->assertJson(['processed' => false, 'message' => 'Payment already processed']);

    Http::assertSentCount(1);
    expect($this->payment->fresh()->paid_at->equalTo($paidAt))->toBeTrue();
});

test('shop_transaction_id alone does not find the payment', function () {
    Http::fake();

    $this->postJson('/api/client-payment/webhook/octo', [
        'shop_transaction_id' => (string) $this->payment->id,
        'status' => 'succeeded',
    ])->assertUnprocessable();

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment, [
        'octo_payment_UUID' => 'unknown-uuid',
    ]))->assertNotFound();

    Http::assertNothingSent();
    expect($this->payment->fresh()->paid_at)->toBeNull();
});

test('amount mismatch is not applied', function () {
    fakeOctoStatus($this->payment, 'succeeded', ['total_sum' => 1]);

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))
        ->assertOk()
        ->assertJson(['processed' => false, 'message' => 'Amount mismatch']);

    expect($this->payment->fresh()->paid_at)->toBeNull();
});

test('currency mismatch is not applied', function () {
    fakeOctoStatus($this->payment, 'succeeded', ['currency' => 'UZS']);

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))
        ->assertOk()
        ->assertJson(['processed' => false]);

    expect($this->payment->fresh()->paid_at)->toBeNull();
});

test('uuid returned by Octo must match the notification', function () {
    fakeOctoStatus($this->payment, 'succeeded', ['octo_payment_UUID' => 'other-uuid']);

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))->assertUnprocessable();

    expect($this->payment->fresh()->paid_at)->toBeNull();
});

test('Octo status API failure changes nothing', function () {
    Http::fake([OCTO_TEST_STATUS_URL => Http::response('down', 500)]);

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))->assertStatus(502);

    $this->payment->refresh();
    expect($this->payment->paid_at)->toBeNull()
        ->and($this->payment->provider_status)->toBeNull();
});

test('signature is checked when unique_key is configured', function () {
    config(['payments.octobank.unique_key' => 'octo-unique']);
    fakeOctoStatus($this->payment, 'succeeded');

    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment, ['signature' => 'bad']))
        ->assertUnauthorized();
    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment))
        ->assertUnauthorized();

    Http::assertNothingSent();
    expect($this->payment->fresh()->paid_at)->toBeNull();

    $signature = strtoupper(sha1('octo-unique' . 'octo-uuid-1' . 'succeeded'));
    $this->postJson('/api/client-payment/webhook/octo', octoNotification($this->payment, ['signature' => $signature]))
        ->assertOk();

    expect($this->payment->fresh()->paid_at)->not->toBeNull();
});
