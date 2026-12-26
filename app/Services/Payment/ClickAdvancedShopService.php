<?php

namespace App\Services\Payment;

use App\Models\ClickBalancePayment;
use App\Models\CommercialOffer;
use App\Models\Currency;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\CommercialOffers\CommercialOfferPaymeSettlement;
use App\Services\Discounts\ClientDiscountService;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ClickAdvancedShopService
{
    public function __construct(
        private PaymeMerchantService $payme,
        private CommercialOfferPaymeSettlement $settlement,
    ) {
    }

    public function acceptsOffer(CommercialOffer $offer): bool
    {
        return $this->payme->acceptsOffer($offer);
    }

    public function checkoutDetails(string $account): array
    {
        $organization = $this->organization($account);
        if (!$organization) {
            return ['error' => 'organization'];
        }

        $resolved = $this->payableAmount($organization);
        if ($resolved === null) {
            return ['error' => 'offer'];
        }

        try {
            $checkoutUrl = $this->checkoutUrl((string) $organization->order_number, $resolved['tiyin']);
        } catch (Throwable) {
            return ['error' => 'configuration'];
        }

        return [
            'checkout_url' => $checkoutUrl,
            'account' => (string) $organization->order_number,
            'amount' => $resolved['number'],
            'commercial_offer_id' => $resolved['offer_id'],
        ];
    }

    public function checkoutUrl(string $orderNumber, int $amountTiyin): string
    {
        $account = $this->normalizeOrderNumber($orderNumber);
        $serviceId = trim((string) config('services.click_advanced.service_id'));
        $merchantId = trim((string) config('services.click_advanced.merchant_id'));
        $returnUrl = trim((string) config('services.click_advanced.return_url'));

        if ($account === null || $amountTiyin <= 0
            || !ctype_digit($serviceId) || !ctype_digit($merchantId) || (int) $serviceId < 1 || (int) $merchantId < 1
            || ($returnUrl !== '' && (!filter_var($returnUrl, FILTER_VALIDATE_URL)
                || !str_starts_with($returnUrl, 'https://')))) {
            throw new \RuntimeException('Ссылка Click временно недоступна.');
        }

        $params = [
            'service_id' => $serviceId,
            'merchant_id' => $merchantId,
            'amount' => $this->amountString($amountTiyin),
            'transaction_param' => $account,
        ];
        if ($returnUrl !== '') {
            $params['return_url'] = $returnUrl;
        }

        return 'https://my.click.uz/services/pay/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function createInvoice(string $account): array
    {
        $organization = $this->organization($account);
        if (!$organization) {
            return ['error' => 'organization'];
        }

        $resolved = $this->payableAmount($organization);
        if ($resolved === null) {
            return ['error' => 'offer'];
        }

        $phone = preg_replace('/\D+/', '', (string) $organization->phone);
        if (!preg_match('/^998[0-9]{9}$/D', $phone)) {
            return ['error' => 'phone'];
        }

        $serviceId = trim((string) config('services.click_advanced.service_id'));
        $merchantUserId = trim((string) config('services.click_advanced.merchant_user_id'));
        $secretKey = (string) config('services.click_advanced.secret_key');
        if (!ctype_digit($serviceId) || !ctype_digit($merchantUserId) || $secretKey === '') {
            return ['error' => 'configuration'];
        }

        $timestamp = (string) time();
        $merchantTransId = $account . '-' . Str::ulid();

        try {
            $response = Http::asJson()->acceptJson()
                ->withHeaders(['Auth' => $merchantUserId . ':' . sha1($timestamp . $secretKey) . ':' . $timestamp])
                ->connectTimeout(3)->timeout(10)
                ->post('https://api.click.uz/v2/merchant/invoice/create', [
                    'service_id' => (int) $serviceId,
                    'amount' => $resolved['number'],
                    'phone_number' => $phone,
                    'merchant_trans_id' => $merchantTransId,
                ]);
        } catch (ConnectionException $e) {
            Log::error('CLICK invoice request failed', ['organization_id' => $organization->id, 'exception' => $e::class]);

            return ['error' => 'provider'];
        }

        $data = $response->json();
        if (!$response->successful() || !is_array($data)
            || !in_array($data['error_code'] ?? null, [0, '0'], true)
            || filter_var($data['invoice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            Log::warning('CLICK invoice was not created', [
                'organization_id' => $organization->id,
                'http_status' => $response->status(),
                'error_code' => is_array($data) ? ($data['error_code'] ?? null) : null,
            ]);

            return ['error' => 'provider'];
        }

        Log::info('CLICK invoice created', [
            'organization_id' => $organization->id,
            'invoice_id' => (string) $data['invoice_id'],
            'merchant_trans_id' => $merchantTransId,
        ]);

        return [
            'invoice_id' => (string) $data['invoice_id'],
            'merchant_trans_id' => $merchantTransId,
            'account' => (string) $organization->order_number,
            'amount' => $resolved['number'],
            'commercial_offer_id' => $resolved['offer_id'],
        ];
    }

    public function handle(array $payload): array
    {
        $serviceId = $payload['service_id'] ?? null;
        if ((!is_int($serviceId) && !is_string($serviceId))
            || (string) $serviceId !== (string) config('services.click_advanced.service_id')) {
            return $this->result([], -8, 'Неверный service_id');
        }

        $action = $payload['action'] ?? null;

        if ($action === 0) {
            $params = $payload['params'] ?? null;

            $account = $this->account(is_array($params) ? ($params['account'] ?? null) : null);

            try {
                $organization = $account ? $this->organization($account) : null;

                if (!$organization) {
                    return $this->result([], -5, 'Организация не найдена');
                }

                $resolved = $this->payableAmount($organization);

                return $resolved
                    ? $this->result([], 0, 'Успешно', ['params' => [
                        'account' => (string) $organization->order_number,
                        'amount' => $resolved['number'],
                        'organization_name' => $organization->legal_name ?: $organization->name,
                        'TIN' => (string) $organization->INN,
                    ]])
                    : $this->result([], -5, 'Нет неоплаченного подключения в сумах');

            } catch (Throwable $e) {
                $this->logFailure($e, 0, 0);

                return $this->result([], -7, 'Проверка организации недоступна');
            }
        }

        if ($action !== 1 && $action !== 2) {
            return $this->result([], -3, 'Действие не поддерживается');
        }

        $ids = [
            'click_paydoc_id' => $payload['click_paydoc_id'] ?? null,
            'attempt_trans_id' => $payload['attempt_trans_id'] ?? null,
        ];

        if ((string) config('services.click_advanced.secret_key') === '') {
            return $this->result($ids, -7, 'Оплата временно недоступна');
        }

        $paydocId = $this->positiveId($ids['click_paydoc_id']);

        $attemptId = $this->positiveId($ids['attempt_trans_id']);

        $params = $payload['params'] ?? null;

        if (!$paydocId || !$attemptId || !is_array($params) || array_is_list($params)) {
            return $this->result($ids, -8, 'Некорректный запрос');
        }

        $signatureError = $this->signatureError($payload, $params);

        if ($signatureError !== 0) {
            return $this->result($ids, $signatureError, $signatureError === -1 ? 'Ошибка подписи' : 'Некорректный запрос');
        }

        $account = $this->account($params['account'] ?? null);

        if (!$account) {
            return $this->result($ids, -5, 'Организация не найдена');
        }

        $amount = $this->amount($params['amount'] ?? null);

        if ($amount === null) {
            return $this->result($ids, -2, 'Некорректная сумма');
        }

        try {
            if ($action === 1) {
                return $this->prepare($ids, $paydocId, $attemptId, $account, $amount);
            }

            Log::info('CLICK Advanced Shop Confirm received', [
                'click_paydoc_id' => $paydocId,
                'attempt_trans_id' => $attemptId,
                'merchant_prepare_id' => $payload['merchant_prepare_id'] ?? null,
                'account' => $account,
                'amount' => $amount,
                'provider_error' => $payload['error'] ?? null,
            ]);

            return $this->confirm($payload, $ids, $paydocId, $attemptId, $account, $amount);

        } catch (Throwable $e) {
            
            $this->logFailure($e, $paydocId, $attemptId);

            return $this->result($ids, -7, 'Не удалось обработать платёж');
        }
    }
    

    private function signatureError(array $payload, array $params): int
    {
        $signTime = $payload['sign_time'] ?? null;

        $signString = $payload['sign_string'] ?? null;

        $parsedTime = is_string($signTime)
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $signTime)
            : false;

        if (!$parsedTime || $parsedTime->format('Y-m-d H:i:s') !== $signTime
            || !is_string($signString) || !preg_match('/^[0-9a-f]{32}$/i', $signString)) {
            return -8;
        }

        $signed = (string) $payload['click_paydoc_id']
            . (string) $payload['attempt_trans_id']
            . (string) $payload['service_id']
            . (string) config('services.click_advanced.secret_key');

        foreach ($params as $value) {
            if (!is_string($value) && !is_int($value) && !(is_float($value) && is_finite($value))) {
                return -8;
            }
            $signed .= (string) $value;
        }

        $signed .= (string) $payload['action'] . $signTime;

        return hash_equals(md5($signed), strtolower($signString)) ? 0 : -1;
    }

    private function prepare(array $ids, int $paydocId, int $attemptId, string $account, string $amount): array
    {
        $existing = ClickBalancePayment::query()
            ->where('click_paydoc_id', $paydocId)
            ->where('attempt_trans_id', $attemptId)
            ->first();

        if ($existing) {
            return $this->preparedResult($ids, $existing, $account, $amount);
        }

        if (ClickBalancePayment::query()->where('paid_paydoc_id', $paydocId)->exists()) {
            return $this->result($ids, -4, 'Платёж уже проведён');
        }

        $previous = ClickBalancePayment::query()->where('click_paydoc_id', $paydocId)->first();

        if ($previous && $previous->account !== $account) {
            return $this->result($ids, -5, 'Организация не совпадает');
        }
        if ($previous && $previous->amount !== $amount) {
            return $this->result($ids, -2, 'Сумма не совпадает');
        }

        $organization = $this->organization($account);
        if (!$organization) {
            return $this->result($ids, -5, 'Организация не найдена');
        }

        $resolved = $this->payableAmount($organization);
        if ($resolved === null) {
            return $this->result($ids, -5, 'Нет неоплаченного подключения в сумах');
        }
        if ($amount !== $resolved['sum']) {
            return $this->result($ids, -2, 'Некорректная сумма');
        }

        $currencyId = $this->uzsCurrencyId();
        if ($currencyId === null) {
            return $this->result($ids, -7, 'Оплата временно недоступна');
        }

        try {
            $payment = ClickBalancePayment::query()->create([
                'click_paydoc_id' => $paydocId,
                'attempt_trans_id' => $attemptId,
                'organization_id' => $organization->id,
                'commercial_offer_id' => $resolved['offer_id'],
                'account' => $account,
                'amount' => $amount,
                'currency_id' => $currencyId,
                'status' => 'prepared',
            ]);

            return $this->preparedResult($ids, $payment, $account, $amount);

        } catch (Throwable $e) {
            try {
                $existing = ClickBalancePayment::query()
                    ->where('click_paydoc_id', $paydocId)
                    ->where('attempt_trans_id', $attemptId)
                    ->first();

                if ($existing) {
                    return $this->preparedResult($ids, $existing, $account, $amount);
                }
            } catch (Throwable) {
        
            }

            $this->logFailure($e, $paydocId, $attemptId);

            return $this->result($ids, -7, 'Не удалось подготовить платёж');
        }
    }

    private function preparedResult(array $ids, ClickBalancePayment $payment, string $account, string $amount): array
    {
        if (ClickBalancePayment::query()
            ->where('paid_paydoc_id', $payment->click_paydoc_id)
            ->where('id', '!=', $payment->id)
            ->exists()) {

            return $this->result($ids, -4, 'Платёж уже проведён');
        }

        if ($payment->account !== $account) {
            return $this->result($ids, -5, 'Организация не совпадает');
        }

        if ($payment->amount !== $amount) {
            return $this->result($ids, -2, 'Сумма не совпадает');
        }

        if ($payment->status === 'cancelled') {
            return $this->result($ids, -9, 'Платёж отменён');
        }

        if ($payment->status === 'prepared') {
            $organization = $this->organization($account);
            $resolved = $organization ? $this->payableAmount($organization) : null;

            if ($resolved === null || $resolved['offer_id'] !== (int) $payment->commercial_offer_id) {
                return $this->result($ids, -5, 'Нет неоплаченного подключения в сумах');
            }

            if ($amount !== $resolved['sum']) {
                return $this->result($ids, -2, 'Некорректная сумма');
            }
        }

        return $this->result($ids, 0, 'Успешно', [
            'merchant_prepare_id' => (string) $payment->id,
            'params' => ['account' => $account],
        ]);
    }

    private function confirm(array $payload, array $ids, int $paydocId, int $attemptId, string $account, string $amount): array
    {
        $prepareId = filter_var($payload['merchant_prepare_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $providerError = $payload['error'] ?? 0;

        if ($prepareId === false || !is_int($prepareId) || !is_int($providerError) || $providerError > 0) {
            return $this->result($ids, -8, 'Некорректный запрос');
        }

        $paidOffer = null;
        $paidStatus = null;

        try {
            $result = DB::transaction(function () use ($ids, $paydocId, $attemptId, $prepareId, $account, $amount, $providerError, &$paidOffer, &$paidStatus) {
                $payment = ClickBalancePayment::query()
                    ->where('click_paydoc_id', $paydocId)
                    ->where('attempt_trans_id', $attemptId)
                    ->lockForUpdate()
                    ->first();

                if (!$payment || (int) $payment->id !== $prepareId) {
                    return $this->result($ids, -6, 'Транзакция не найдена');
                }

                if ($payment->account !== $account) {
                    return $this->result($ids, -5, 'Организация не совпадает');
                }

                if ($payment->amount !== $amount) {
                    return $this->result($ids, -2, 'Сумма не совпадает');
                }

                if ($payment->status === 'cancelled') {
                    return $this->result($ids, -9, 'Платёж отменён');
                }

                if ($payment->status !== 'prepared' && $payment->status !== 'paid') {
                    return $this->result($ids, -8, 'Некорректный статус платежа');
                }

                if ($providerError < 0) {
                    if ($payment->status === 'paid') {
                        return $this->result($ids, -4, 'Платёж уже проведён');
                    }

                    $payment->status = 'cancelled';
                    $payment->provider_error = $providerError;
                    $payment->cancelled_at = now();
                    $payment->save();

                    return $this->result($ids, -9, 'Платёж отменён');
                }

                if ($payment->status === 'paid') {
                    return $this->confirmedResult($ids, $payment);
                }

                if (ClickBalancePayment::query()
                    ->where('paid_paydoc_id', $paydocId)
                    ->where('id', '!=', $payment->id)
                    ->exists()) {
                    return $this->result($ids, -4, 'Платёж уже проведён');
                }

                if (!Organization::query()->whereKey($payment->organization_id)->exists()) {
                    return $this->result($ids, -7, 'Организация недоступна');
                }

                $offer = $payment->commercial_offer_id
                    ? CommercialOffer::query()->whereKey($payment->commercial_offer_id)->lockForUpdate()->first()
                    : null;
                if (!$this->canSettle($payment, $offer)) {
                    $payment->status = 'cancelled';
                    $payment->cancelled_at = now();
                    $payment->save();

                    return $this->result($ids, -5, 'Нет неоплаченного подключения в сумах');
                }

                $status = $this->settlement->settleClick($offer, $payment);
                $payment->paid_paydoc_id = $paydocId;
                $payment->status = 'paid';
                $payment->paid_at = now();
                $payment->save();

                $paidOffer = $offer->fresh();
                $paidStatus = $status->fresh();

                return $this->confirmedResult($ids, $payment);

            }, 3);
        } catch (Throwable $e) {
            try {
                $paid = ClickBalancePayment::query()->where('paid_paydoc_id', $paydocId)->first();

                if ($paid) {
                    if ((int) $paid->attempt_trans_id !== $attemptId) {
                        return $this->result($ids, -4, 'Платёж уже проведён');
                    }
                    
                    if ((int) $paid->id === $prepareId && $paid->account === $account && $paid->amount === $amount) {
                        return $paid->status === 'paid'
                            ? $this->confirmedResult($ids, $paid)
                            : $this->result($ids, -9, 'Платёж отменён');
                    }
                }
            } catch (Throwable) {
                
            }

            $this->logFailure($e, $paydocId, $attemptId);

            return $this->result($ids, -7, 'Не удалось подтвердить платёж');
        }

        if ($paidOffer && $paidStatus) {
            try {
                $this->settlement->notify($paidOffer, $paidStatus);
            } catch (Throwable $e) {
                $this->logFailure($e, $paydocId, $attemptId);
            }
        }

        return $result;
    }

    private function confirmedResult(array $ids, ClickBalancePayment $payment): array
    {
        return $this->result($ids, 0, 'Успешно', [
            'merchant_confirm_id' => (string) $payment->id,
            'params' => (object) [],
        ]);
    }

    private function organization(string $account): ?Organization
    {
        $orderNumber = $this->normalizeOrderNumber($account);
        if ($orderNumber === null) {
            return null;
        }

        $organization = Organization::query()
            ->with('client')
            ->where('order_number', $orderNumber)
            ->first();

        if (!$organization || $organization->order_number !== $orderNumber) {
            return null;
        }

        return $organization;
    }

    private function normalizeOrderNumber(string $value): ?string
    {
        $value = trim($value);

        return Organization::isValidOrderNumber($value) ? $value : null;
    }

    /**
     * @return array{tiyin: int, number: int|float, sum: string, offer_id: int}|null
     */
    private function payableAmount(Organization $organization): ?array
    {
        $offer = $this->payme->findPayableOffer($organization);
        if (!$offer) {
            return null;
        }

        $tiyin = PaymeMerchantService::toTiyin((string) $offer->payable_total);
        if ($tiyin <= 0) {
            return null;
        }

        return [
            'tiyin' => $tiyin,
            'number' => $this->amountNumber($tiyin),
            'sum' => $this->amountString($tiyin),
            'offer_id' => (int) $offer->id,
        ];
    }

    private function amountString(int $tiyin): string
    {
        return intdiv($tiyin, 100) . '.' . str_pad((string) ($tiyin % 100), 2, '0', STR_PAD_LEFT);
    }

    private function amountNumber(int $tiyin): int|float
    {
        return $tiyin % 100 === 0 ? intdiv($tiyin, 100) : round($tiyin / 100, 2);
    }

    private function uzsCurrencyId(): ?int
    {
        $currencyId = Currency::query()->where('symbol_code', 'UZS')->value('id');

        return $currencyId ? (int) $currencyId : null;
    }

    private function canSettle(ClickBalancePayment $payment, ?CommercialOffer $offer): bool
    {
        if (!$offer || !$payment->commercial_offer_id) {
            return false;
        }

        if ((int) $offer->id !== (int) $payment->commercial_offer_id
            || (int) $offer->organization_id !== (int) $payment->organization_id
            || $offer->saved_at === null
            || in_array((string) $offer->status, ['paid', 'canceled'], true)
            || strtoupper((string) $offer->payable_currency) !== 'UZS'
            || $this->isPaid($offer)) {
            return false;
        }

        $expected = PaymeMerchantService::toTiyin((string) $offer->payable_total);

        return $expected > 0 && $expected === PaymeMerchantService::toTiyin((string) $payment->amount)
            && app(ClientDiscountService::class)->reclaim($offer); // скидку могла забрать более новая оплата
    }

    private function isPaid(CommercialOffer $offer): bool
    {
        if ((string) $offer->status === 'paid') {
            return true;
        }

        if ($offer->offerStatuses()->where('status', 'paid')->exists()) {
            return true;
        }

        return $offer->payment_id
            && Payment::query()->whereKey($offer->payment_id)->whereNotNull('paid_at')->exists();
    }

    private function account(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) ? $this->normalizeOrderNumber($value) : null;
    }

    private function amount(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        $raw = (string) $value;
        if (!preg_match('/^(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,2}))?$/D', $raw, $matches)) {
            return null;
        }

        $normalized = $matches[1] . '.' . str_pad($matches[2] ?? '', 2, '0');

        return $normalized === '0.00' ? null : $normalized;
    }

    private function positiveId(mixed $value): ?int
    {
        if (!is_int($value)) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    private function result(array $ids, int $error, string $note, array $extra = []): array
    {
        return $ids + $extra + ['error' => $error, 'error_note' => $note];
    }

    private function logFailure(Throwable $e, int $paydocId, int $attemptId): void
    {
        Log::error('CLICK balance payment failed', [
            'click_paydoc_id' => $paydocId,
            'attempt_trans_id' => $attemptId,
            'exception' => $e::class,
        ]);
    }

}
