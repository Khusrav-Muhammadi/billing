<?php

use App\Models\Payment;
use App\Models\PaymentItem;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * POST /api/client-payment/webhook/alif: подпись Signature = base64(HMAC-SHA256(тело, секрет)),
 * статус и сумма перепроверяются через getInvoice.
 */

const ALIF_TEST_GET_INVOICE_URL = 'https://alif.test/v2/getInvoice';
const ALIF_TEST_SECRET = 'alif-webhook-secret';

beforeEach(function () {
    config([
        'payments.alif.token' => 'alif-token',
        'payments.alif.webhook_secret' => ALIF_TEST_SECRET,
        'payments.alif.get_invoice_url' => ALIF_TEST_GET_INVOICE_URL,
    ]);

    $this->payment = Payment::query()->create([
        'name' => 'Client',
        'phone' => '998901234567',
        'email' => 'client@example.com',
        'sum' => '1000.0000',
        'payment_type' => 'alif',
        'transaction_id' => 'alif-invoice-1',
    ]);
    PaymentItem::query()->create(['payment_id' => $this->payment->id, 'service_name' => 'Тариф', 'price' => '1000.00']);
});

function alifBody(array $override = []): string
{
    return json_encode(array_merge([
        'id' => 'alif-invoice-1',
        'price' => 100000,
        'payment' => ['id' => 'alif-payment-1', 'amount' => 100000, 'status' => 'SUCCEEDED'],
    ], $override));
}

function alifSign(string $body, string $secret = ALIF_TEST_SECRET): string
{
    return base64_encode(hash_hmac('sha256', $body, $secret, true));
}

function sendAlifWebhook($test, string $body, ?string $signature)
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($signature !== null) {
        $server['HTTP_SIGNATURE'] = $signature;
    }

    return $test->call('POST', '/api/client-payment/webhook/alif', [], [], [], $server, $body);
}

function fakeAlifInvoice(string $status, int $amount = 100000, string $id = 'alif-invoice-1'): void
{
    Http::fake([
        ALIF_TEST_GET_INVOICE_URL => Http::response([
            'id' => $id,
            'price' => $amount,
            'payment' => ['id' => 'alif-payment-1', 'amount' => $amount, 'status' => $status],
        ]),
    ]);
}

test('webhook without signature is rejected with 401', function () {
    Http::fake();

    sendAlifWebhook($this, alifBody(), null)->assertUnauthorized();

    Http::assertNothingSent();
    $this->payment->refresh();
    expect($this->payment->paid_at)->toBeNull()->and($this->payment->provider_status)->toBeNull();
});

test('webhook with a wrong signature is rejected with 401', function () {
    Http::fake();

    sendAlifWebhook($this, alifBody(), alifSign(alifBody(), 'other-secret'))->assertUnauthorized();
    // Подпись от другого тела.
    sendAlifWebhook($this, alifBody(), alifSign(alifBody(['price' => 1])))->assertUnauthorized();

    Http::assertNothingSent();
    expect($this->payment->fresh()->paid_at)->toBeNull();
});

test('without configured secret the signature is skipped but the status is still checked in Alif', function () {
    config(['payments.alif.webhook_secret' => null]);
    fakeAlifInvoice('PENDING');

    sendAlifWebhook($this, alifBody(), null)->assertOk()->assertJson(['processed' => false]);

    expect($this->payment->fresh()->paid_at)->toBeNull();
    Http::assertSent(fn (HttpRequest $r) => $r->url() === ALIF_TEST_GET_INVOICE_URL);
});

test('signed webhook is not applied when Alif says the invoice is not paid', function () {
    fakeAlifInvoice('PENDING');

    $body = alifBody();
    sendAlifWebhook($this, $body, alifSign($body))->assertOk()->assertJson(['processed' => false]);

    expect($this->payment->fresh()->paid_at)->toBeNull();
    Http::assertSent(fn (HttpRequest $r) => $r->url() === ALIF_TEST_GET_INVOICE_URL
        && $r['id'] === 'alif-invoice-1'
        && $r->hasHeader('Token', 'alif-token'));
});

test('genuine signed webhook marks the payment paid', function () {
    fakeAlifInvoice('SUCCEEDED');

    $body = alifBody();
    sendAlifWebhook($this, $body, alifSign($body))->assertOk();

    $this->payment->refresh();
    expect($this->payment->paid_at)->not->toBeNull()
        ->and($this->payment->provider_status)->toBe('SUCCEEDED');
});

test('repeated signed webhook is idempotent', function () {
    fakeAlifInvoice('SUCCEEDED');
    $body = alifBody();

    sendAlifWebhook($this, $body, alifSign($body))->assertOk();
    sendAlifWebhook($this, $body, alifSign($body))
        ->assertOk()
        ->assertJson(['processed' => false, 'message' => 'Payment already processed']);

    Http::assertSentCount(1);
});

test('amount mismatch is not applied', function () {
    fakeAlifInvoice('SUCCEEDED', 100);

    $body = alifBody();
    sendAlifWebhook($this, $body, alifSign($body))->assertOk()->assertJson(['message' => 'Amount mismatch']);

    expect($this->payment->fresh()->paid_at)->toBeNull();
});
