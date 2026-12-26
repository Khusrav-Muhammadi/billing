<?php

namespace App\Services\Payment;

use App\Exceptions\CheckoutUnavailableException;
use App\Exceptions\PaymentException;
use App\Models\CommercialOffer;
use App\Models\Payment;
use App\Models\PaymentCheckoutAttempt;
use App\Services\Currency\CurrencyConverter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Рабочая ссылка Octo для платежа.
 *
 * Ссылка живёт TTL_MINUTES, а после отказа банка мертва сразу: повтор с тем же shop_transaction_id отвечает
 * canceled. Поэтому при каждом нажатии «Оплатить» проверяем прошлую попытку и, если она закрыта или истекла,
 * создаём новую с новым номером (694, 694-2, 694-3). Пока прошлая попытка живая, отдаём её же: две живые ссылки
 * на один платёж — это риск двойного списания.
 */
class OctoCheckoutService
{
    public const TTL_MINUTES = 15;

    /** Почти истёкшую ссылку не отдаём: клиент не успеет ввести карту. */
    private const MIN_LEFT_MINUTES = 2;

    /** Сколько ждём итога по истёкшей попытке, которую клиент начал оплачивать. */
    private const SETTLE_MINUTES = 15;

    private const MAX_NEW_ATTEMPTS = 3;

    public function __construct(private readonly OctoBankProvider $octo)
    {
    }

    /**
     * @param  string  $currency  валюта суммы платежа (payable_currency КП)
     *
     * @throws CheckoutUnavailableException  текст можно показать клиенту
     * @throws PaymentException  Octo не создал ссылку
     */
    public function urlFor(Payment $payment, string $currency): string
    {
        $currency = CurrencyConverter::code($currency);
        if ($currency !== CardPaymentCurrencyService::providerCurrency('octo')) {
            throw new CheckoutUnavailableException(sprintf(
                'Картой Visa можно оплатить только сумму в USD, а в этом платеже %s. Создайте оплату заново.',
                $currency !== '' ? $currency : 'валюта не указана'
            ));
        }

        try {
            return Cache::lock('octo-checkout:' . $payment->id, 90)->block(20, fn (): string => $this->resolve($payment->refresh(), $currency));
        } catch (LockTimeoutException) {
            throw new CheckoutUnavailableException('Ссылка на оплату уже создаётся. Подождите несколько секунд и попробуйте снова.');
        }
    }

    private function resolve(Payment $payment, string $currency): string
    {
        if ($payment->paid_at) {
            throw new CheckoutUnavailableException('Этот платёж уже оплачен.');
        }

        $attempt = $this->lastAttempt($payment, $currency);
        if ($attempt && !PaymentCheckoutAttempt::isClosedStatus($attempt->status) && ($url = $this->reusableUrl($attempt))) {
            return $url;
        }

        return $this->create($payment, $currency);
    }

    /** Ссылка живой попытки; null — нужна новая. */
    private function reusableUrl(PaymentCheckoutAttempt $attempt): ?string
    {
        $status = $this->remoteStatus($attempt);
        if ($status !== null && $status !== $attempt->status) {
            $attempt->forceFill(['status' => $status])->save();
        }

        if ($status === 'succeeded') {
            // Уведомление банка могло потеряться: проводим оплату сразу.
            app(OnlinePaymentSettlement::class)->refresh($attempt->payment);

            throw new CheckoutUnavailableException('Оплата уже прошла. Доступ обновится автоматически.');
        }
        if (PaymentCheckoutAttempt::isClosedStatus($status)) {
            return null;
        }

        $expiresAt = $attempt->expires_at ?? $attempt->created_at;
        if (trim((string) $attempt->url) !== '' && $expiresAt?->gt(now()->addMinutes(self::MIN_LEFT_MINUTES))) {
            return (string) $attempt->url;
        }

        // Клиент начал платить (или Octo не ответил) и срок только что вышел: деньги могли списаться.
        if ($status !== 'created' && $expiresAt?->copy()->addMinutes(self::SETTLE_MINUTES)->isFuture()) {
            throw new CheckoutUnavailableException('Прошлая попытка оплаты ещё обрабатывается банком. Попробуйте снова через 15 минут.');
        }

        return null;
    }

    private function remoteStatus(PaymentCheckoutAttempt $attempt): ?string
    {
        try {
            $data = $this->octo->getPaymentStatus((string) $attempt->shop_transaction_id);
        } catch (\Throwable $e) {
            Log::warning('Octo checkout: status check failed', ['payment_id' => $attempt->payment_id, 'attempt_id' => $attempt->id, 'error' => $e->getMessage()]);

            return null;
        }

        return strtolower(trim((string) ($data['status'] ?? ''))) ?: null;
    }

    private function lastAttempt(Payment $payment, string $currency): ?PaymentCheckoutAttempt
    {
        $attempt = PaymentCheckoutAttempt::query()
            ->where('payment_id', $payment->id)
            ->where('provider', PaymentCheckoutAttempt::PROVIDER_OCTO)
            ->orderByDesc('id')
            ->first();
        if ($attempt || trim((string) $payment->transaction_id) === '') {
            return $attempt;
        }

        // Платёж создан до появления таблицы попыток: его первая ссылка лежит в КП.
        return PaymentCheckoutAttempt::query()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentCheckoutAttempt::PROVIDER_OCTO,
            'shop_transaction_id' => (string) $payment->id,
            'provider_payment_id' => (string) $payment->transaction_id,
            'url' => CommercialOffer::query()->where('payment_id', $payment->id)->value('payment_link'),
            'amount' => $payment->sum,
            'currency' => $currency,
            'status' => $payment->provider_status,
            'expires_at' => $payment->created_at?->copy()->addMinutes(self::TTL_MINUTES),
        ]);
    }

    private function create(Payment $payment, string $currency): string
    {
        [$basket, $total] = $this->basket($payment);
        $number = PaymentCheckoutAttempt::query()
            ->where('payment_id', $payment->id)
            ->where('provider', PaymentCheckoutAttempt::PROVIDER_OCTO)
            ->count();

        for ($try = 0; $try < self::MAX_NEW_ATTEMPTS; $try++) {
            $number++;
            $shopTransactionId = $number === 1 ? (string) $payment->id : $payment->id . '-' . $number;
            $expiresAt = now()->addMinutes(self::TTL_MINUTES);
            $data = $this->prepare($payment, $shopTransactionId, $currency, $basket, $total);
            $status = strtolower(trim((string) ($data['status'] ?? 'created')));
            $uuid = trim((string) ($data['octo_payment_UUID'] ?? ''));
            $url = trim((string) ($data['octo_pay_url'] ?? ''));

            PaymentCheckoutAttempt::query()->create([
                'payment_id' => $payment->id,
                'provider' => PaymentCheckoutAttempt::PROVIDER_OCTO,
                'shop_transaction_id' => $shopTransactionId,
                'provider_payment_id' => $uuid !== '' ? $uuid : null,
                'url' => $url !== '' ? $url : null,
                'amount' => $total,
                'currency' => $currency,
                'status' => $status,
                'expires_at' => $expiresAt,
            ]);

            if (PaymentCheckoutAttempt::isClosedStatus($status)) {
                continue; // этот номер в Octo уже закрыт, берём следующий
            }
            if ($url === '' || $uuid === '') {
                throw new PaymentException('OCTO: ссылка оплаты не пришла в ответе провайдера.');
            }

            $payment->update(['sum' => $total, 'transaction_id' => $uuid]);

            return $url;
        }

        throw new PaymentException('OCTO: провайдер не открыл новую попытку оплаты.');
    }

    /** @return array<string, mixed> блок data ответа Octo */
    private function prepare(Payment $payment, string $shopTransactionId, string $currency, array $basket, string $total): array
    {
        $response = Http::asJson()
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(20)
            ->post((string) config('payments.octobank.url'), [
                'octo_shop_id' => (int) config('payments.octobank.shop_id'),
                'octo_secret' => (string) config('payments.octobank.shop_secret'),
                'shop_transaction_id' => $shopTransactionId,
                'auto_capture' => true,
                'test' => false,
                'init_time' => now()->format('Y-m-d H:i:s'),
                'user_data' => [
                    'user_id' => (string) $payment->id,
                    'phone' => (string) $payment->phone,
                    'email' => (string) $payment->email,
                ],
                'total_sum' => $total,
                'currency' => $currency,
                'description' => 'Оплата услуг',
                'basket' => $basket,
                'return_url' => route('client-payment.online.success', ['payment' => $payment->id]),
                'notify_url' => route('client-payment.webhook.octo'),
                'language' => 'ru',
                'ttl' => self::TTL_MINUTES,
            ]);

        $json = $response->json();
        if (!is_array($json) || ($json['error'] ?? null) !== 0) {
            throw new PaymentException('OCTO error: ' . (string) (data_get($json, 'errMessage') ?: data_get($json, 'apiMessageForDevelopers') ?: 'HTTP ' . $response->status()));
        }

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @return array{0: list<array<string, mixed>>, 1: string} корзина и её сумма до цента */
    private function basket(Payment $payment): array
    {
        $rows = [];
        $totalCents = 0;
        foreach ($payment->paymentItems()->orderBy('id')->get(['id', 'service_name', 'price']) as $item) {
            $cents = (int) round((float) $item->price * 100);
            if ($cents <= 0) {
                throw new PaymentException("OCTO: некорректная цена позиции «{$item->service_name}»: {$item->price}");
            }
            $totalCents += $cents;
            $rows[] = [
                'position_desc' => (string) $item->service_name,
                'count' => 1,
                'price' => number_format($cents / 100, 2, '.', ''),
                'spic' => '00305001001000000',
            ];
        }
        if ($rows === []) {
            throw new PaymentException('OCTO: пустая корзина (basket). Добавь хотя бы 1 позицию.');
        }

        return [$rows, number_format($totalCents / 100, 2, '.', '')];
    }
}
