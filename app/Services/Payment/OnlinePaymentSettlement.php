<?php

namespace App\Services\Payment;

use App\Events\CommercialOfferExtraServicesPaidStatusEvent;
use App\Events\CommercialOfferPaidStatusEvent;
use App\Events\CommercialOfferRenewalNoChangePaidStatusEvent;
use App\Events\CommercialOfferRenewalPaidStatusEvent;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\Payment;
use App\Models\PaymentCheckoutAttempt;
use App\Models\User;
use App\Services\Discounts\ClientDiscountService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Проведение оплаты Octo и Alif. Вызывают вебхуки, страница возврата из банка, повторная выдача ссылки
 * и app:reconcile-online-payments: потерянный вебхук не оставляет клиента без оплаченного.
 *
 * Уведомлению не доверяем: статус и сумму всегда берём запросом в банк.
 */
class OnlinePaymentSettlement
{
    /** Валюта ссылок Octo, созданных до таблицы payment_checkout_attempts. */
    private const OCTO_CURRENCY = 'USD';

    public function __construct(private readonly OctoBankProvider $octo, private readonly AlifPayProvider $alif)
    {
    }

    public function octo(Payment $payment, ?PaymentCheckoutAttempt $attempt, string $uuid, array $payload = []): JsonResponse
    {
        if ($this->alreadySettled($payment)) {
            if (strtolower((string) data_get($payload, 'status')) === 'succeeded' && $uuid !== (string) $payment->transaction_id) {
                Log::critical('Octo webhook: possible second charge for a paid payment, check and refund', [
                    'payment_id' => $payment->id,
                    'paid_uuid' => $payment->transaction_id,
                    'second_uuid' => $uuid,
                ]);
            }

            return $this->answer(false, 'Payment already processed');
        }

        try {
            $remote = $this->octo->getPaymentStatus((string) ($attempt?->shop_transaction_id ?? $payment->id));
        } catch (\Throwable $e) {
            return $this->checkFailed('Octo', $payment, $e);
        }

        if (trim((string) data_get($remote, 'octo_payment_UUID', '')) !== $uuid) {
            Log::warning('Octo webhook: UUID mismatch', ['payment_id' => $payment->id, 'notified_uuid' => $uuid, 'octo_uuid' => data_get($remote, 'octo_payment_UUID')]);

            return response()->json(['success' => false, 'message' => 'Payment mismatch'], 422);
        }

        $status = strtolower(trim((string) data_get($remote, 'status', '')));
        $success = $status === 'succeeded';
        $attempt?->forceFill(['status' => $status])->save();

        // Отказ по старой ссылке не должен затирать данные новой, по которой клиент платит сейчас.
        if (! $success && $attempt && $uuid !== (string) $payment->transaction_id) {
            return $this->answer(false, 'Payment status is not successful');
        }

        if ($success) {
            // Сумма и валюта — той ссылки, по которой заплатили.
            $expectedSum = $attempt?->amount ?? $payment->sum;
            $expectedCurrency = strtoupper((string) ($attempt?->currency ?? self::OCTO_CURRENCY));
            $paidSum = data_get($remote, 'total_sum', data_get($payload, 'total_sum'));
            $paidCurrency = strtoupper(trim((string) data_get($remote, 'currency', $expectedCurrency)));

            if (! is_numeric($paidSum) || round((float) $paidSum, 2) !== round((float) $expectedSum, 2) || $paidCurrency !== $expectedCurrency) {
                Log::critical('Octo webhook: amount or currency mismatch, payment not applied', [
                    'payment_id' => $payment->id,
                    'expected_sum' => (string) $expectedSum,
                    'expected_currency' => $expectedCurrency,
                    'paid_sum' => $paidSum,
                    'paid_currency' => $paidCurrency,
                ]);

                return $this->answer(false, 'Amount mismatch');
            }
        }

        $paidTime = data_get($remote, 'payed_time') ?: data_get($payload, 'payed_time');

        return $this->apply(
            $payment, $success, $status, $uuid, $payload ?: $remote,
            $paidTime ? Carbon::parse((string) $paidTime) : now(),
            trim((string) (data_get($remote, 'rrn') ?: data_get($payload, 'rrn') ?: $uuid))
        );
    }

    public function alif(Payment $payment, array $payload = []): JsonResponse
    {
        if ($this->alreadySettled($payment)) {
            return $this->answer(false, 'Payment already processed');
        }

        $invoiceId = (string) $payment->transaction_id;
        try {
            $invoice = $this->alif->getInvoice($invoiceId);
        } catch (\Throwable $e) {
            return $this->checkFailed('Alif', $payment, $e);
        }

        if (trim((string) data_get($invoice, 'id', '')) !== $invoiceId) {
            Log::warning('Alif webhook: invoice id mismatch', ['payment_id' => $payment->id, 'invoice_id' => data_get($invoice, 'id')]);

            return response()->json(['success' => false, 'message' => 'Payment mismatch'], 422);
        }

        $status = strtoupper(trim((string) data_get($invoice, 'payment.status', '')));
        $success = $status === 'SUCCEEDED';

        if ($success) {
            // Alif работает в тийинах (UZS): сумма счёта — позиции оплаты * 100, как при создании ссылки.
            $expected = (int) $payment->paymentItems()->get(['price'])->sum(static fn ($item): int => (int) round(((float) $item->price) * 100));
            $paid = data_get($invoice, 'payment.amount', data_get($invoice, 'price'));

            if (! is_numeric($paid) || (int) $paid !== $expected) {
                Log::critical('Alif webhook: amount mismatch, payment not applied', ['payment_id' => $payment->id, 'expected_tiyin' => $expected, 'paid_tiyin' => $paid]);

                // 200: иначе Alif будет повторять вебхук, а потом отменит оплату. Разбирать вручную.
                return $this->answer(false, 'Amount mismatch');
            }
        }

        return $this->apply(
            $payment, $success, $status, $invoiceId, $payload ?: $invoice, now(),
            trim((string) (data_get($invoice, 'payment.id') ?: $invoiceId))
        );
    }

    /** Спросить банк об итоге и провести оплату, если она прошла: paid, failed или pending. */
    public function refresh(Payment $payment): string
    {
        $type = strtolower((string) $payment->payment_type);
        if (! $payment->paid_at && trim((string) $payment->transaction_id) !== '') {
            if ($type === 'octo') {
                $attempts = PaymentCheckoutAttempt::query()
                    ->where('payment_id', $payment->id)
                    ->where('provider', PaymentCheckoutAttempt::PROVIDER_OCTO)
                    ->whereNotNull('provider_payment_id')
                    ->orderByDesc('id')
                    ->get();
                if ($attempts->isEmpty() && ! PaymentCheckoutAttempt::isClosedStatus($payment->provider_status)) {
                    // Ссылка создана до таблицы попыток: в Octo она под номером платежа.
                    $this->octo($payment, null, (string) $payment->transaction_id);
                }
                foreach ($attempts->reject(fn (PaymentCheckoutAttempt $attempt): bool => PaymentCheckoutAttempt::isClosedStatus($attempt->status)) as $attempt) {
                    $this->octo($payment->refresh(), $attempt, (string) $attempt->provider_payment_id);
                }
            } elseif ($type === 'alif') {
                $this->alif($payment);
            }
            $payment->refresh();
        }

        return match (true) {
            $payment->paid_at !== null => 'paid',
            PaymentCheckoutAttempt::isClosedStatus($payment->provider_status) => 'failed',
            default => 'pending',
        };
    }

    private function apply(Payment $payment, bool $success, string $providerStatus, string $providerPaymentId, array $payload, Carbon $paidAt, string $orderNumber): JsonResponse
    {
        $payment->forceFill([
            'provider_status' => $providerStatus,
            'transaction_id' => $providerPaymentId,
            'webhook_payload' => $payload,
        ] + ($success ? ['paid_at' => $paidAt] : []))->save();

        if (! $success) {
            return $this->answer(false, 'Payment status is not successful');
        }

        $paid = DB::transaction(function () use ($payment, $paidAt, $orderNumber): ?array {
            $offer = $this->offerQuery($payment)->lockForUpdate()->first();
            if (! $offer || $offer->hasPaidStatus()) {
                // Деньги пришли, а проводить некуда: КП удалили или его уже оплатили другой ссылкой.
                Log::critical('Online payment received but not applied, check and refund or link manually', [
                    'payment_id' => $payment->id,
                    'commercial_offer_id' => $offer?->id ?? $payment->commercial_offer_id,
                    'reason' => $offer ? 'offer is already paid' : 'offer not found',
                ]);

                return null;
            }

            $offer->organization?->client?->update(['is_active' => 1, 'is_demo' => 0]);
            $this->syncClientPartner($offer);

            $offer->update(['status' => 'paid', 'status_date' => $paidAt->toDateString()]);
            // Могли оплатить по прежней ссылке: в КП остаётся тот платёж, по которому пришли деньги.
            $offer->forceFill(['payment_id' => $payment->id])->save();
            app(ClientDiscountService::class)->settle($offer);

            $status = $offer->offerStatuses()->create([
                'status' => 'paid',
                'status_date' => $paidAt->toDateString(),
                'payment_method' => 'card',
                'account_id' => null,
                'payment_order_number' => $orderNumber ?: null,
                'author_id' => null,
            ]);

            return [$offer->fresh(), $status->fresh()];
        });

        if (! $paid) {
            return $this->answer(false, 'Offer not found or already paid');
        }

        [$offer, $status] = $paid;
        match (trim((string) ($offer->request_type ?: 'connection'))) {
            'connection_extra_services' => CommercialOfferExtraServicesPaidStatusEvent::dispatch($offer, $status),
            'renewal' => CommercialOfferRenewalPaidStatusEvent::dispatch($offer, $status),
            'renewal_no_changes' => CommercialOfferRenewalNoChangePaidStatusEvent::dispatch($offer, $status),
            default => CommercialOfferPaidStatusEvent::dispatch($offer, $status),
        };

        return $this->answer(true, 'Payment registered');
    }

    /**
     * Оплата уже проведена: у платежа есть paid_at, а КП (если есть) уже в статусе paid.
     * Повторный вебхук тогда отвечает 200 и ничего не меняет.
     */
    private function alreadySettled(Payment $payment): bool
    {
        if (! $payment->paid_at) {
            return false;
        }

        $offer = $this->offerQuery($payment)->first();

        return ! $offer || $offer->hasPaidStatus();
    }

    /** КП платежа, даже если в КП уже стоит следующая ссылка. */
    private function offerQuery(Payment $payment)
    {
        return CommercialOffer::query()
            ->where(fn ($query) => $query->where('payment_id', $payment->id)
                ->when($payment->commercial_offer_id, fn ($q, $id) => $q->orWhere('id', $id)));
    }

    /** КП, созданное админом от себя, не переводит клиента на админа. */
    private function syncClientPartner(CommercialOffer $offer): void
    {
        $partnerId = (int) $offer->partner_id;
        $client = $offer->organization?->client;
        if ($client && $partnerId > 0 && (int) $client->partner_id !== $partnerId
            && User::query()->whereKey($partnerId)->whereRaw('LOWER(role) = ?', ['partner'])->exists()) {
            $client->partner_id = $partnerId;
            $client->save();
        }
    }

    private function answer(bool $processed, string $message): JsonResponse
    {
        return response()->json(['success' => true, 'processed' => $processed, 'message' => $message]);
    }

    private function checkFailed(string $provider, Payment $payment, \Throwable $e): JsonResponse
    {
        Log::warning("{$provider} webhook: status check failed", ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

        return response()->json(['success' => false, 'message' => 'Payment status check failed'], 502);
    }
}
