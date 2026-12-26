<?php

namespace App\Services\Payment;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class OnlineCheckoutLinkService
{
    public function __construct(private readonly OctoCheckoutService $octo)
    {
    }

    /** @param  string  $currency  валюта суммы платежа (payable_currency КП) */
    public function createUrl(Payment $payment, string $currency): string
    {
        $type = strtolower(trim((string) $payment->payment_type));

        if ($type === 'alif') {
            return $this->generateAlifPayLink($payment);
        }

        if ($type === 'octo') {
            return $this->octo->urlFor($payment, $currency);
        }

        throw new \InvalidArgumentException('Онлайн-оплата доступна только для Alif и Visa.');
    }

    private function generateAlifPayLink(Payment $payment): string
    {
        $secretKey = trim($this->toSafeString(config('payments.alif.token')));
        $url = trim($this->toSafeString(config('payments.alif.url')));
        $paymentPage = trim($this->toSafeString(config('payments.alif.payment_page')));

        if (!$secretKey || !$url) {
            throw new \Exception('Alif Pay: не настроен token/url в config(payments.alif).');
        }
        if ($paymentPage === '') {
            throw new \Exception('Alif Pay: не настроен payment_page в config(payments.alif).');
        }

        $items = $payment->paymentItems()->get(['service_name', 'price']);
        if ($items->isEmpty()) {
            throw new \Exception('Alif Pay: пустой список услуг (items).');
        }

        $alifItems = $items->map(function ($item) {
            return [
                'name' => (string) $item->service_name,
                'amount' => 1,
                'price' => (int) round(((float) $item->price) * 100),
            ];
        })->values()->all();

        $amount = array_reduce($alifItems, static function ($sum, $i) {
            return $sum + ($i['price'] * $i['amount']);
        }, 0);

        $orderData = [
            'amount' => $amount,
            'order_id' => (string) $payment->id,
            'description' => 'Оплата услуг',
            'detail' => 'Оплата за услуги',
            'items' => $alifItems,
            'webhook_url' => route('client-payment.webhook.alif'),
            'email' => (string) $payment->email,
            'phone' => (string) $payment->phone,
            'full_name' => (string) $payment->name,
            'success_url' => $this->paymentReturnUrl($payment),
            'redirect_url' => $this->paymentReturnUrl($payment),
            'fail_url' => $this->paymentReturnUrl($payment),
        ];

        $response = Http::withHeaders([
            'Token' => $secretKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])->post($url, $orderData);

        if (!$response->successful()) {
            throw new \Exception('Ошибка при создании платежа Alif Pay (HTTP ' . $response->status() . '): ' . $response->body());
        }

        $json = $response->json();
        if (!is_array($json)) {
            throw new \Exception('Alif Pay: ответ не JSON. Ответ: ' . $response->body());
        }

        $invoiceId = '';
        foreach ([
            data_get($json, 'id'),
            data_get($json, 'data.id'),
            data_get($json, 'invoice.id'),
            data_get($json, 'invoice_id'),
            data_get($json, 'result.id'),
            data_get($json, 'data.invoice_id'),
            data_get($json, 'data.invoice.id'),
            data_get($json, 'result.invoice_id'),
            data_get($json, 'result.invoice.id'),
            data_get($json, 'data'),
            data_get($json, 'invoice'),
            data_get($json, 'result'),
        ] as $candidate) {
            $value = $this->extractInvoiceId($candidate);
            if ($value !== '') {
                $invoiceId = $value;
                break;
            }
        }

        if ($invoiceId === '') {
            $providerMessage = trim($this->toSafeString(data_get($json, 'message') ?? data_get($json, 'error') ?? ''));
            $details = $providerMessage !== '' ? $providerMessage : $response->body();
            throw new \Exception('Alif Pay: не пришел invoice id. Ответ: ' . $details);
        }

        if (Schema::hasColumn('payments', 'transaction_id')) {
            $payment->forceFill([
                'transaction_id' => $invoiceId,
            ])->save();
        }

        return $paymentPage . rawurlencode($invoiceId);
    }

    private function paymentReturnUrl(Payment $payment): string
    {
        return route('client-payment.online.success', ['payment' => $payment->id]);
    }

    private function toSafeString($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value) || is_numeric($value) || is_bool($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE);

            return is_string($json) ? $json : '';
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return '';
    }

    private function extractInvoiceId($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        if (!is_array($value)) {
            return '';
        }

        foreach (['id', 'invoice_id', 'invoiceId', 'uuid', 'payment_id'] as $key) {
            $candidate = $value[$key] ?? null;
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        foreach ($value as $nested) {
            $candidate = $this->extractInvoiceId($nested);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }
}
