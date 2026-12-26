<?php

namespace App\Http\Controllers;

use App\Events\CommercialOfferExtraServicesPaidStatusEvent;
use App\Events\CommercialOfferPaidStatusEvent;
use App\Events\CommercialOfferRenewalNoChangePaidStatusEvent;
use App\Events\CommercialOfferRenewalPaidStatusEvent;
use App\Http\Requests\ClientPaymentRequest;
use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentCheckoutAttempt;
use App\Models\PaymentItem;
use App\Models\User;
use App\Services\ClientPaymentInvoiceEmailService;
use App\Services\Mailing\BrevoMailService;
use App\Services\Payment\InvoicePaymentItemPresenter;
use App\Services\Payment\AlifPayProvider;
use App\Services\Payment\ClickAdvancedShopService;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Payment\CardPaymentCurrencyService;
use App\Services\Payment\OctoBankProvider;
use App\Services\Payment\OctoCheckoutService;
use App\Services\Payment\PaymeMerchantService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

class ClientPaymentController extends Controller
{
    /** Валюта платежей Octo без КП (раздел «Оплаты») и ссылок, созданных до таблицы payment_checkout_attempts. */
    private const OCTO_CURRENCY = 'USD';

    /** На сколько сумма из браузера может отличаться от КП из-за другого курса. */
    private const RATE_DRIFT = 0.15;

    public function index()
    {
        $clients = Payment::query()
            ->with('paymentItems')
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('payments', compact('clients'));
    }

    public function invoice(Payment $payment, InvoicePaymentItemPresenter $presenter)
    {
        $payment->load('paymentItems');
        $offer = CommercialOffer::query()
            ->with([
                'organization:id,name,legal_name,INN,email,phone,order_number',
                'items.tariff:id,name',
                'aiItems.plan:id,name,category',
            ])
            ->where('payment_id', $payment->id)
            ->first();

        $presenter->enrich($payment, $offer);

        return view('payments-invoice', [
            'payment' => $payment,
            'offer' => $offer,
            'organizationOrderNumber' => (string) ($offer?->organization?->order_number ?? ''),
        ]);
    }

    public function onlinePaymentSuccess(Payment $payment)
    {
        return response('Оплата принята. Статус подключения обновится автоматически после подтверждения платежной системы.', 200);
    }

    public function updateInvoiceCustomer(Payment $payment, Request $request)
    {
        $data = $request->validate([
            'field' => ['required', 'string', 'in:legal_name,INN,email,phone'],
            'value' => ['nullable', 'string', 'max:255'],
        ]);

        $offer = CommercialOffer::query()
            ->with('organization:id,name,legal_name,INN,email,phone,order_number')
            ->where('payment_id', $payment->id)
            ->firstOrFail();

        $organization = $offer->organization;
        abort_if(!$organization, 404, 'Организация не найдена');

        $field = $data['field'];
        $value = trim((string) ($data['value'] ?? ''));

        $organization->forceFill([
            $field => $value !== '' ? $value : null,
        ])->save();

        $organization->refresh();

        return response()->json([
            'success' => true,
            'customer' => $this->invoiceCustomerData($organization),
        ]);
    }

    public function sendInvoiceEmail(Payment $payment, ClientPaymentInvoiceEmailService $invoiceEmailService)
    {
        try {
            $result = $invoiceEmailService->send($payment);

            return back()->with('success', 'Счет отправлен на почту: ' . $result['email']);
        } catch (\Throwable $exception) {
            return back()->withErrors(['error' => $exception->getMessage()]);
        }
    }

    /**
     * Уведомление Octo о статусе платежа (notify_url из prepare_payment).
     *
     * Телу запроса не доверяем: платёж ищем только по octo_payment_UUID (он же payments.transaction_id),
     * статус и сумму берём из запроса в Octo (OctoBankProvider::getPaymentStatus), а не из уведомления.
     * Если задан unique_key, проверяем и подпись уведомления.
     */
    public function octoWebhook(Request $request, OctoBankProvider $octo)
    {
        $payload = $request->all();
        $providerPaymentId = trim((string)data_get($payload, 'octo_payment_UUID', ''));
        $notifiedStatus = (string)data_get($payload, 'status', '');

        if ($providerPaymentId === '') {
            return response()->json(['success' => false, 'message' => 'Payment id not found'], 422);
        }

        if (!$octo->verifyNotificationSignature($providerPaymentId, $notifiedStatus, (string)data_get($payload, 'signature', ''))) {
            Log::warning('Octo webhook: invalid signature', ['octo_payment_UUID' => $providerPaymentId, 'ip' => $request->ip()]);

            return response()->json(['success' => false, 'message' => 'Invalid signature'], 401);
        }

        // У платежа может быть несколько ссылок (OctoCheckoutService): уведомление приходит по любой из них.
        $attempt = PaymentCheckoutAttempt::query()
            ->with('payment')
            ->where('provider', PaymentCheckoutAttempt::PROVIDER_OCTO)
            ->where('provider_payment_id', $providerPaymentId)
            ->first();
        $payment = $attempt?->payment ?? Payment::query()->where('transaction_id', $providerPaymentId)->first();

        if (!$payment) {
            return response()->json(['success' => false, 'message' => 'Payment not found'], 404);
        }

        if ($this->onlinePaymentAlreadySettled($payment)) {
            if (strtolower($notifiedStatus) === 'succeeded' && $providerPaymentId !== (string)$payment->transaction_id) {
                Log::critical('Octo webhook: possible second charge for a paid payment, check and refund', [
                    'payment_id' => $payment->id,
                    'paid_uuid' => $payment->transaction_id,
                    'second_uuid' => $providerPaymentId,
                ]);
            }

            return response()->json(['success' => true, 'processed' => false, 'message' => 'Payment already processed']);
        }

        try {
            $remote = $octo->getPaymentStatus((string)($attempt?->shop_transaction_id ?? $payment->id));
        } catch (\Throwable $e) {
            Log::warning('Octo webhook: status check failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Payment status check failed'], 502);
        }

        if (trim((string)data_get($remote, 'octo_payment_UUID', '')) !== $providerPaymentId) {
            Log::warning('Octo webhook: UUID mismatch', [
                'payment_id' => $payment->id,
                'notified_uuid' => $providerPaymentId,
                'octo_uuid' => data_get($remote, 'octo_payment_UUID'),
            ]);

            return response()->json(['success' => false, 'message' => 'Payment mismatch'], 422);
        }

        $status = strtolower(trim((string)data_get($remote, 'status', '')));
        $success = $status === 'succeeded';
        $attempt?->forceFill(['status' => $status])->save();

        // Отказ по старой ссылке не должен затирать данные новой, по которой клиент платит сейчас.
        if (!$success && $attempt && $providerPaymentId !== (string)$payment->transaction_id) {
            return response()->json(['success' => true, 'processed' => false, 'message' => 'Payment status is not successful']);
        }

        if ($success) {
            // Сумма и валюта — той ссылки, по которой заплатили.
            $expectedSum = $attempt?->amount ?? $payment->sum;
            $expectedCurrency = strtoupper((string)($attempt?->currency ?? self::OCTO_CURRENCY));
            $paidSum = data_get($remote, 'total_sum', data_get($payload, 'total_sum'));
            $paidCurrency = strtoupper(trim((string)data_get($remote, 'currency', $expectedCurrency)));

            if (!$this->sameMoney($paidSum, $expectedSum) || $paidCurrency !== $expectedCurrency) {
                Log::warning('Octo webhook: amount or currency mismatch, payment not applied', [
                    'payment_id' => $payment->id,
                    'expected_sum' => (string)$expectedSum,
                    'expected_currency' => $expectedCurrency,
                    'paid_sum' => $paidSum,
                    'paid_currency' => $paidCurrency,
                ]);

                return response()->json(['success' => true, 'processed' => false, 'message' => 'Amount mismatch']);
            }
        }

        $paidTime = data_get($remote, 'payed_time') ?: data_get($payload, 'payed_time');
        $paidAt = $paidTime ? Carbon::parse((string)$paidTime) : now();

        $result = $this->handleOnlinePaymentWebhook(
            payment: $payment,
            success: $success,
            providerStatus: $status,
            providerPaymentId: $providerPaymentId,
            payload: $payload,
            paidAt: $paidAt,
            paymentOrderNumber: trim((string)(data_get($remote, 'rrn') ?: data_get($payload, 'rrn') ?: $providerPaymentId))
        );

        return response()->json($result);
    }

    /**
     * Вебхук Alif об оплате счёта (webhook_url из создания счёта).
     *
     * Сначала подпись: заголовок Signature = base64(HMAC-SHA256(сырое тело, ALIF_WEBHOOK_SECRET)).
     * Без неё или с неверной подписью — 401 без побочных эффектов. Затем статус и сумма
     * перепроверяются запросом getInvoice в Alif.
     */
    public function alifWebhook(Request $request, AlifPayProvider $alif)
    {
        if (!$alif->verifyWebhookSignature($request->getContent(), $request->header('Signature'))) {
            Log::warning('Alif webhook: invalid or missing signature', ['ip' => $request->ip()]);

            return response()->json(['success' => false, 'message' => 'Invalid signature'], 401);
        }

        $payload = $request->all();
        $providerPaymentId = trim((string)(data_get($payload, 'id') ?: data_get($payload, 'payload.id')));

        if ($providerPaymentId === '') {
            return response()->json(['success' => false, 'message' => 'Payment id not found'], 422);
        }

        $payment = Payment::query()
            ->where('transaction_id', $providerPaymentId)
            ->first();

        if (!$payment) {
            return response()->json(['success' => false, 'message' => 'Payment not found'], 404);
        }

        if ($this->onlinePaymentAlreadySettled($payment)) {
            return response()->json(['success' => true, 'processed' => false, 'message' => 'Payment already processed']);
        }

        try {
            $invoice = $alif->getInvoice($providerPaymentId);
        } catch (\Throwable $e) {
            Log::warning('Alif webhook: invoice check failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Payment status check failed'], 502);
        }

        if (trim((string)data_get($invoice, 'id', '')) !== $providerPaymentId) {
            Log::warning('Alif webhook: invoice id mismatch', ['payment_id' => $payment->id, 'invoice_id' => data_get($invoice, 'id')]);

            return response()->json(['success' => false, 'message' => 'Payment mismatch'], 422);
        }

        $status = strtoupper(trim((string)data_get($invoice, 'payment.status', '')));
        $success = $status === 'SUCCEEDED';

        if ($success) {
            // Alif работает в тийинах (UZS): сумма счёта — позиции оплаты * 100, как при создании ссылки.
            $expected = $this->alifInvoiceAmount($payment);
            $paid = data_get($invoice, 'payment.amount', data_get($invoice, 'price'));

            if (!is_numeric($paid) || (int)$paid !== $expected) {
                Log::warning('Alif webhook: amount mismatch, payment not applied', [
                    'payment_id' => $payment->id,
                    'expected_tiyin' => $expected,
                    'paid_tiyin' => $paid,
                ]);

                // 200: иначе Alif будет повторять вебхук, а потом отменит оплату. Разбирать вручную.
                return response()->json(['success' => true, 'processed' => false, 'message' => 'Amount mismatch']);
            }
        }

        $result = $this->handleOnlinePaymentWebhook(
            payment: $payment,
            success: $success,
            providerStatus: $status,
            providerPaymentId: $providerPaymentId,
            payload: $payload,
            paidAt: now(),
            paymentOrderNumber: trim((string)(data_get($invoice, 'payment.id') ?: $providerPaymentId))
        );

        return response()->json($result);
    }

    /**
     * Оплата уже проведена: у платежа есть paid_at, а КП (если есть) уже в статусе paid.
     * Повторный вебхук тогда отвечает 200 и ничего не меняет.
     */
    private function onlinePaymentAlreadySettled(Payment $payment): bool
    {
        if (!$payment->paid_at) {
            return false;
        }

        $offer = CommercialOffer::query()->where('payment_id', $payment->id)->first();
        if (!$offer) {
            return true;
        }

        return (string)$offer->status === 'paid'
            || $offer->offerStatuses()->where('status', 'paid')->exists();
    }

    /** Суммы в одной валюте совпадают до цента. */
    private function sameMoney($paid, $expected): bool
    {
        try {
            return $paid !== null && $this->moneyToCents($paid) === $this->moneyToCents($expected);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Сумма счёта Alif в тийинах — та же формула, что в generateAlifPayLink и OnlineCheckoutLinkService. */
    private function alifInvoiceAmount(Payment $payment): int
    {
        return (int)$payment->paymentItems()->get(['price'])->sum(
            static fn($item): int => (int)round(((float)$item->price) * 100)
        );
    }

    private function invoiceCustomerData(Organization $organization): array
    {
        return [
            'legal_name' => (string) ($organization->legal_name ?: $organization->name ?: ''),
            'INN' => (string) ($organization->INN ?? ''),
            'email' => (string) ($organization->email ?? ''),
            'phone' => (string) ($organization->phone ?? ''),
        ];
    }

    public function store(ClientPaymentRequest $request)
    {
        $data = $request->validated();
        $commercialOffer = null;
        $commercialOfferId = isset($data['commercial_offer_id'])
            ? (int) $data['commercial_offer_id']
            : (isset($data['offer_id']) ? (int) $data['offer_id'] : null);

        try {
            if ($commercialOfferId) {
                $commercialOffer = CommercialOffer::query()
                    ->with([
                        'latestOfferStatus' => function ($query) {
                            $query->select([
                                'commercial_offer_statuses.id',
                                'commercial_offer_statuses.commercial_offer_id',
                                'commercial_offer_statuses.status',
                            ]);
                        },
                    ])
                    ->find($commercialOfferId);
                if (!$commercialOffer) {
                    throw new \Exception('КП не найдено.');
                }

                $isPaidOffer = (string) ($commercialOffer->latestOfferStatus?->status ?? '') === 'paid'
                    || (string) ($commercialOffer->status ?? '') === 'paid';

                if ($isPaidOffer) {
                    throw new \Exception('Это подключение уже оплачено. Повторная генерация ссылки недоступна.');
                }
            }

            // Партнёр оплачивает только своё сохранённое КП и только от своего имени.
            $authUser = Auth::user();
            $isAdmin = mb_strtolower(trim((string) ($authUser?->role ?? ''))) === 'admin';
            if (!$isAdmin) {
                if (!$commercialOffer) {
                    throw new \Exception('Сначала сохраните подключение, затем можно оплачивать.');
                }
                $authId = (int) ($authUser?->id ?? 0);
                if ((int) $commercialOffer->partner_id !== $authId && (int) $commercialOffer->created_by !== $authId) {
                    throw new \Exception('КП не найдено.');
                }
                if (isset($data['partner_id']) && (int) $data['partner_id'] !== $authId) {
                    throw new \Exception('Оплатить можно только от своего имени.');
                }
            }

            $discounts = app(ClientDiscountService::class);

            // Payme и Click сами берут последнее неоплаченное КП в сумах.
            // Сумма из окна генератора может не сойтись с ним — в ссылку всё равно идёт сумма этого КП.
            if (in_array(($data['payment_type'] ?? ''), ['payme', 'click'], true)) {
                $commercialOffer = $this->latestPayableOffer($commercialOffer, $isAdmin, (int) ($authUser?->id ?? 0));
                $data['sum'] = round($discounts->fullPayable($commercialOffer)['total'], 2);
                $data['commercial_offer_id'] = $commercialOffer->id;
                $data['data'] = [[
                    'name' => 'Оплата подключения',
                    'price' => $data['sum'],
                ]];
            } elseif ($commercialOffer) {
                // Карта, счёт и наличные: сумма из сохранённого КП, не из запроса. Здесь она полная, скидка клиента — ниже.
                $payable = $discounts->fullPayable($commercialOffer);
                $this->assertPaymentMatchesOffer($commercialOffer, $data, $payable);
                $data['data'] = $this->fitItemsToTotal((array) ($data['data'] ?? []), $payable['total']);
                $data['sum'] = round($payable['total'], 2);
            }

            if (($data['payment_type'] ?? '') === 'payme') {
                $this->assertPaymeOffer($commercialOffer);
            }

            if (($data['payment_type'] ?? '') === 'click') {
                $this->assertClickOffer($commercialOffer);
            }

            DB::beginTransaction();

            $organizationId = $data['organization_id'] ?? null;
            $partnerId = isset($data['partner_id']) ? (int) $data['partner_id'] : null;
            if (!$organizationId && isset($data['name']) && is_numeric($data['name'])) {
                $organizationId = (int) $data['name'];
            }

            $partner = null;
            $useClientContactData = false;
            if ($partnerId) {
                // Админ, создающий подключение от себя, выступает как партнёр: данные и письма — на его почту.
                $selfAdmin = $isAdmin && $partnerId === (int) ($authUser?->id ?? 0);
                $partner = User::query()
                    ->where('id', $partnerId)
                    ->when(!$selfAdmin, fn ($q) => $q->whereRaw('LOWER(role) = ?', ['partner']))
                    ->select('id', 'name', 'email', 'phone', 'account_id')
                    ->first();

                if (!$partner) {
                    throw new \Exception('Партнёр не найден.');
                }

                $useClientContactData = (int) $partner->id === 11;
            }

            if ($organizationId) {
                $organization = Organization::query()
                    ->with('client:id,name,phone,email,contact_person')
                    ->find($organizationId);

                if (!$organization) {
                    throw new \Exception('Организация не найдена');
                }

                if ($commercialOffer && (int) $commercialOffer->organization_id !== (int) $organization->id) {
                    throw new \Exception('Организация платежа не совпадает с сохраненным КП.');
                }

                if ($partner && !$useClientContactData) {
                    $data['name'] = (string) ($partner->name ?? ($data['name'] ?? ''));
                    $data['phone'] = (string) ($partner->phone ?? ($data['phone'] ?? ''));
                    $data['email'] = (string) ($partner->email ?? ($data['email'] ?? ''));
                } elseif ($useClientContactData) {
                    $data['name'] = (string) (
                        $organization->client?->name
                        ?: ($organization->client?->contact_person ?: ($organization->name ?? ($data['name'] ?? '')))
                    );
                    $data['phone'] = (string) ($organization->client?->phone ?: ($organization->phone ?: ($data['phone'] ?? '')));
                    $data['email'] = (string) ($organization->client?->email ?: ($organization->email ?: ($data['email'] ?? '')));
                } else {
                    $data['name'] = (string) ($organization->name ?? $data['name']);
                    $data['phone'] = (string) ($organization->phone ?: ($organization->client?->phone ?: ($data['phone'] ?? '')));
                    $data['email'] = (string) ($organization->email ?: ($organization->client?->email ?: ($data['email'] ?? '')));
                }
            }

            if (!isset($data['email']) || trim((string) $data['email']) === '') {
                if ($partner && !$useClientContactData) {
                    throw new \Exception('У выбранного партнёра не указан email для оплаты.');
                }
                throw new \Exception('Не указана почта (email) для оплаты. Укажи email у организации или клиента.');
            }

            if ($partner && !$useClientContactData && (!isset($data['phone']) || trim((string) $data['phone']) === '')) {
                throw new \Exception('У выбранного партнёра не указан номер телефона для оплаты.');
            }

            // Скидка клиента уменьшает сумму к оплате до пересчёта под карту. Цена КП остаётся прежней.
            $discount = $commercialOffer ? $discounts->apply($commercialOffer) : null;
            if ($discount !== null && $discount['payable'] <= 0) {
                $message = $this->awaitManualConfirmation($commercialOffer, $isAdmin);
                DB::commit();

                return $request->expectsJson()
                    ? response()->json(['error' => $message], 422)
                    : redirect()->back()->withErrors(['error' => $message]);
            }
            if ($discount !== null) {
                $data['data'] = ClientDiscountService::scaleItems(array_values((array) ($data['data'] ?? [])), $discount['payable']);
                $data['sum'] = $discount['payable'];
            }

            // Карта списывает в своей валюте: Octo — USD. Цена КП остаётся в валюте клиента, меняется только сумма к оплате.
            // Нет курса — исключение, ссылка не создаётся.
            $chargeCurrency = self::OCTO_CURRENCY;
            if ($commercialOffer && !in_array($data['payment_type'], ['payme', 'click'], true)) {
                $charge = app(CardPaymentCurrencyService::class)->applyToOffer($commercialOffer, (string) $data['payment_type'], array_values((array) ($data['data'] ?? [])));
                $data['data'] = $charge['items'];
                $data['sum'] = $charge['total'];
                $chargeCurrency = $charge['currency'];
            }

            $payment = Payment::create([
                'name' => trim($this->toSafeString($data['name'] ?? '')),
                'phone' => preg_replace('/\D+/', '', $this->toSafeString($data['phone'] ?? '')),
                'email' => trim($this->toSafeString($data['email'] ?? '')),
                'sum' => $this->toDecimal($data['sum'] ?? 0),
                'payment_type' => trim($this->toSafeString($data['payment_type'] ?? '')),
            ]);

            $statusAccountId = null;
            if (($data['payment_type'] ?? null) === 'invoice' && $partner && $partner->account_id) {
                $statusAccountId = (int) $partner->account_id;
            }

            $paymentItems = is_array($data['data'] ?? null) ? $data['data'] : [];
            if (empty($paymentItems)) {
                throw new \Exception('Список услуг для оплаты пуст.');
            }

            foreach ($paymentItems as $datum) {
                $serviceName = trim($this->toSafeString(data_get($datum, 'name')));
                $price = $this->toDecimal(data_get($datum, 'price'));

                if ($serviceName === '') {
                    throw new \Exception('Некорректное название услуги в данных оплаты.');
                }
                if ($price <= 0) {
                    throw new \Exception('Некорректная сумма позиции оплаты.');
                }

                PaymentItem::create([
                    'payment_id' => $payment->id,
                    'service_name' => $serviceName,
                    'price' => $price,
                ]);
            }

            DB::commit();

            if ($data['payment_type'] === 'invoice') {
                $url = route('client-payment.invoice', $payment);
                // When payment is created via API (partners app), open invoice page in partners UI.
                if ($request->is('api/*')) {
                    $partnersBaseUrl = rtrim((string) config('partners.url', 'https://partners.shamcrm.com'), '/');
                    if ($partnersBaseUrl !== '') {
                        $url = $partnersBaseUrl . '/client-payment/invoice/' . $payment->id;
                    }
                }
                $this->lockCommercialOfferAfterPayment($commercialOffer, $payment, $url, $statusAccountId);
                return $request->expectsJson()
                    ? response()->json(['redirect_url' => $url])
                    : redirect()->to($url);
            }

            if ($data['payment_type'] === 'cash') {
                $url = route('application.index');
                $this->lockCommercialOfferAfterPayment($commercialOffer, $payment, null, null);
                return $request->expectsJson()
                    ? response()->json(['redirect_url' => $url])
                    : redirect()->to($url);
            }

            if ($data['payment_type'] == 'alif') {
                $checkoutUrl = $this->generateAlifPayLink($payment);
                $this->lockCommercialOfferAfterPayment($commercialOffer, $payment, $checkoutUrl, null);

                if ($commercialOffer) {
                    $verificationUrl = URL::temporarySignedRoute('payment.verification.show', now()->addDays(7), array_filter([
                        'provider' => 'alif',
                        'payment' => $payment->id,
                        'return_url' => $this->trustedReturnUrl($request),
                    ]));

                    $this->sendPaymentVerificationLink($commercialOffer, $payment, 'alif', $verificationUrl);
                    $url = $this->trustedReturnUrl($request) ?: $this->partnersApplicationUrl();

                    return $request->expectsJson()
                        ? response()->json(['redirect_url' => $url])
                        : redirect()->to($url);
                }

                return $request->expectsJson()
                    ? response()->json(['redirect_url' => $checkoutUrl])
                    : redirect()->to($checkoutUrl);
            }

            if ($data['payment_type'] == 'octo') {
                $checkoutUrl = app(OctoCheckoutService::class)->urlFor($payment, $chargeCurrency);
                $this->lockCommercialOfferAfterPayment($commercialOffer, $payment, $checkoutUrl, null);

                if ($commercialOffer) {
                    $verificationUrl = URL::temporarySignedRoute('payment.verification.show', now()->addDays(7), array_filter([
                        'provider' => 'octo',
                        'payment' => $payment->id,
                        'return_url' => $this->trustedReturnUrl($request),
                    ]));

                    $this->sendPaymentVerificationLink($commercialOffer, $payment, 'octo', $verificationUrl);
                    $url = $this->trustedReturnUrl($request) ?: $this->partnersApplicationUrl();

                    return $request->expectsJson()
                        ? response()->json(['redirect_url' => $url])
                        : redirect()->to($url);
                }

                return $request->expectsJson()
                    ? response()->json(['redirect_url' => $checkoutUrl])
                    : redirect()->to($checkoutUrl);
            }

            if ($data['payment_type'] == 'payme') {
                $checkoutUrl = $this->generatePaymePayLink($commercialOffer);
                $this->lockCommercialOfferAfterPayment($commercialOffer, $payment, $checkoutUrl, null);

                $verificationUrl = URL::temporarySignedRoute('payment.verification.show', now()->addDays(7), array_filter([
                    'provider' => 'payme',
                    'payment' => $payment->id,
                    'return_url' => $this->trustedReturnUrl($request),
                ]));

                $this->sendPaymentVerificationLink($commercialOffer, $payment, 'payme', $verificationUrl);
                $url = $this->trustedReturnUrl($request) ?: $this->partnersApplicationUrl();

                return $request->expectsJson()
                    ? response()->json(['redirect_url' => $url])
                    : redirect()->to($url);
            }

            if ($data['payment_type'] == 'click') {
                $checkoutUrl = $this->generateClickPayLink($commercialOffer);
                $this->lockCommercialOfferAfterPayment($commercialOffer, $payment, $checkoutUrl, null);

                $verificationUrl = URL::temporarySignedRoute('payment.verification.show', now()->addDays(7), array_filter([
                    'provider' => 'click',
                    'payment' => $payment->id,
                    'return_url' => $this->trustedReturnUrl($request),
                ]));

                $this->sendPaymentVerificationLink($commercialOffer, $payment, 'click', $verificationUrl);
                $url = $this->trustedReturnUrl($request) ?: $this->partnersApplicationUrl();

                return $request->expectsJson()
                    ? response()->json(['redirect_url' => $url])
                    : redirect()->to($url);
            }

            return $request->expectsJson()
                ? response()->json(['redirect_url' => url()->previous()])
                : redirect()->back();

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('ClientPaymentController@store failed', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'payment_type' => $data['payment_type'] ?? null,
                'sum' => $data['sum'] ?? null,
                'commercial_offer_id' => $commercialOfferId,
            ]);

            $msg = 'Ошибка при создании платежа: ' . $e->getMessage();
            return $request->expectsJson()
                ? response()->json(['error' => $msg], 422)
                : redirect()->back()->withErrors(['error' => $msg]);
        }
    }

    private function generateAlifPayLink(Payment $payment)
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
                'name'  => (string) $item->service_name,
                'amount' => 1,
                'price' => (int) round(((float) $item->price) * 100),
            ];
        })->values()->all();

        $amount = array_reduce($alifItems, function ($sum, $i) {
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

    private function latestPayableOffer(?CommercialOffer $requested, bool $isAdmin, int $authId): CommercialOffer
    {
        $organizationId = (int) ($requested?->organization_id ?? 0);
        $organization = $organizationId > 0 ? Organization::query()->find($organizationId) : null;
        $latest = $organization ? app(PaymeMerchantService::class)->findPayableOffer($organization) : null;
        if (!$latest) {
            throw new \Exception('Нет неоплаченного подключения в сумах.');
        }

        if (!$isAdmin && (int) $latest->partner_id !== $authId && (int) $latest->created_by !== $authId) {
            throw new \Exception('КП не найдено.');
        }

        return $latest;
    }

    private function assertPaymeOffer(?CommercialOffer $offer): void
    {
        if (!$offer) {
            throw new \Exception('Сначала сохраните подключение, затем можно оплачивать через Payme.');
        }

        if (strtoupper((string) $offer->payable_currency) !== 'UZS') {
            throw new \Exception('Payme принимает только оплату в сумах.');
        }

        if (!app(PaymeMerchantService::class)->acceptsOffer($offer)) {
            throw new \Exception('Через Payme можно оплатить только последнее неоплаченное подключение в сумах.');
        }
    }

    private function generatePaymePayLink(CommercialOffer $offer): string
    {
        $offer->loadMissing('organization');
        $orderNumber = trim((string) ($offer->organization?->order_number ?? ''));
        if (!Organization::isValidOrderNumber($orderNumber)) {
            throw new \Exception('У организации некорректный ID для оплаты в Payme.');
        }

        $amountTiyin = PaymeMerchantService::toTiyin((string) $offer->payable_total);
        if ($amountTiyin <= 0) {
            throw new \Exception('В КП нет суммы к оплате. Пересохраните подключение.');
        }

        return app(PaymeMerchantService::class)->checkoutUrl($orderNumber, $amountTiyin);
    }

    private function assertClickOffer(?CommercialOffer $offer): void
    {
        if (!$offer) {
            throw new \Exception('Сначала сохраните подключение, затем можно оплачивать через Click.');
        }

        if (strtoupper((string) $offer->payable_currency) !== 'UZS') {
            throw new \Exception('Click принимает только оплату в сумах.');
        }

        if (!app(ClickAdvancedShopService::class)->acceptsOffer($offer)) {
            throw new \Exception('Через Click можно оплатить только последнее неоплаченное подключение в сумах.');
        }
    }

    private function generateClickPayLink(CommercialOffer $offer): string
    {
        $offer->loadMissing('organization');
        $orderNumber = trim((string) ($offer->organization?->order_number ?? ''));
        if (!Organization::isValidOrderNumber($orderNumber)) {
            throw new \Exception('У организации некорректный ID для оплаты в Click.');
        }

        $amountTiyin = PaymeMerchantService::toTiyin((string) $offer->payable_total);
        if ($amountTiyin <= 0) {
            throw new \Exception('В КП нет суммы к оплате. Пересохраните подключение.');
        }

        return app(ClickAdvancedShopService::class)->checkoutUrl($orderNumber, $amountTiyin);
    }

    /**
     * Сумма и позиции оплаты должны совпадать с итогом КП. Генератор считает их одинаково, поэтому расхождение
     * больше копеек — это подмена в запросе. Исключение — КП с пересчётом валют: страница могла посчитать сумму
     * по сегодняшнему курсу, а КП сохранено по вчерашнему. Списываем всё равно сумму из КП (fitItemsToTotal).
     *
     * @param  array{currency: string, total: float, conversion_rate: ?float}  $payable
     */
    private function assertPaymentMatchesOffer(CommercialOffer $offer, array $data, array $payable): void
    {
        $expected = round($payable['total'], 2);
        if ($expected <= 0) {
            throw new \Exception('В КП нет суммы к оплате. Пересохраните подключение.');
        }

        $converted = $payable['conversion_rate'] !== null && $payable['conversion_rate'] > 0;
        $tolerance = $converted ? max(1.0, $expected * self::RATE_DRIFT) : max(1.0, $expected * 0.001);
        $requested = $this->toDecimal($data['sum'] ?? 0);
        $itemsTotal = 0.0;
        foreach ((array) ($data['data'] ?? []) as $datum) {
            $itemsTotal += $this->toDecimal(data_get($datum, 'price'));
        }

        if (abs($requested - $expected) > $tolerance || abs($itemsTotal - $expected) > $tolerance) {
            Log::warning('Payment sum does not match commercial offer', [
                'commercial_offer_id' => $offer->id,
                'expected' => $expected,
                'expected_currency' => $payable['currency'],
                'requested' => $requested,
                'items_total' => $itemsTotal,
                'user_id' => Auth::id(),
            ]);

            throw new \Exception('Сумма оплаты не совпадает с сохранённым КП. Пересохраните подключение и попробуйте снова.');
        }
    }

    /**
     * Позиции платежа, сумма которых до копейки равна сумме КП: провайдер списывает сумму позиций,
     * а не payments.sum. Остаток округления — на самой большой позиции.
     */
    private function fitItemsToTotal(array $items, float $total): array
    {
        $target = (int) round($total * 100);
        $prices = array_map(fn ($item): float => $this->toDecimal(data_get($item, 'price')), $items);
        $sum = array_sum($prices);
        if ($items === [] || $sum <= 0 || $target <= 0) {
            return $items;
        }

        $cents = array_map(fn (float $price): int => (int) round($price / $sum * $total * 100), $prices);
        $largest = array_search(max($cents), $cents, true);
        $cents[$largest] += $target - array_sum($cents);
        foreach ($items as $key => $item) {
            $items[$key]['price'] = $cents[$key] / 100;
        }

        return $items;
    }

    private function lockCommercialOfferAfterPayment(?CommercialOffer $offer, Payment $payment, ?string $paymentLink = null, ?int $statusAccountId = null): void
    {
        if (!$offer) {
            return;
        }

        $paymentMethod = match (strtolower((string) $payment->payment_type)) {
            'invoice' => 'invoice',
            'cash' => 'cash',
            default => 'card',
        };

        $updated = CommercialOffer::query()
            ->where('id', $offer->id)
            ->update([
                'status' => 'pending',
                'locked_at' => now(),
                'payment_id' => $payment->id,
                'payment_link' => $paymentLink,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            throw new \Exception('Не удалось заблокировать КП после генерации ссылки оплаты.');
        }

        $offer->offerStatuses()
            ->where('status', 'pending')
            ->update([
                'status' => 'canceled',
            ]);

        $offer->offerStatuses()->create([
            'status' => 'pending',
            'status_date' => now()->toDateString(),
            'payment_method' => $paymentMethod,
            'author_id' => Auth::id(),
            'account_id' => $paymentMethod === 'invoice' ? $statusAccountId : null,
        ]);
    }

    /**
     * Скидка покрыла КП целиком: провайдер оплату на 0 не примет. Платёж не создаём, КП ставим в ожидание,
     * чтобы администратор подтвердил его кнопкой «Подтвердить». Скидка за КП уже зарезервирована.
     */
    private function awaitManualConfirmation(CommercialOffer $offer, bool $isAdmin): string
    {
        $offer->update(['status' => 'pending', 'locked_at' => now(), 'payment_id' => null, 'payment_link' => null]);
        $offer->offerStatuses()->where('status', 'pending')->update(['status' => 'canceled']);
        $offer->offerStatuses()->create([
            'status' => 'pending',
            'status_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'author_id' => Auth::id(),
            'account_id' => null,
        ]);

        return $isAdmin
            ? "Скидка покрывает КП №{$offer->id} полностью, платить нечего. Откройте «Подключение» и нажмите «Подтвердить» у этого КП: статус «Оплачено», способ «Наличные»."
            : "Скидка покрывает КП №{$offer->id} полностью, платить нечего. Напишите менеджеру shamCRM: он подтвердит подключение без оплаты.";
    }

    private function paymentReturnUrl(Payment $payment): string
    {
        return route('client-payment.online.success', ['payment' => $payment->id]);
    }

    /** Куда вернуть партнёра, если return_url не доверенный: в «Подключение» портала, а не на billing-back. */
    private function partnersApplicationUrl(): string
    {
        return rtrim((string) config('partners.url', 'https://partners.shamcrm.com'), '/') . '/application';
    }

    private function trustedReturnUrl(Request $request): ?string
    {
        $url = trim((string)$request->input('return_url', ''));
        if ($url === '' && $request->is('api/*')) {
            $url = rtrim((string)config('partners.url', 'https://partners.shamcrm.com'), '/') . '/application';
        }

        if ($url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return null;
        }

        $allowedHosts = array_filter([
            parse_url((string)config('app.url'), PHP_URL_HOST),
            parse_url((string)config('partners.url'), PHP_URL_HOST),
            'partners.shamcrm.com',
        ]);

        return in_array($host, $allowedHosts, true) ? $url : null;
    }

    private function sendPaymentVerificationLink(
        CommercialOffer $offer,
        Payment $payment,
        string $provider,
        string $verificationUrl
    ): void {
        $offer->loadMissing([
            'organization:id,name,email,client_id',
            'organization.client:id,name,email',
            'partner:id,name,email',
        ]);

        $partnerId = (int) ($offer->partner_id ?? 0);
        $email = '';
        $recipientName = '';

        if ($partnerId > 0 && $partnerId !== 11) {
            $email = trim((string) ($offer->partner?->email ?? ''));
            if ($email === '') {
                $email = trim((string) ($offer->partner_email ?? ''));
            }
            $recipientName = trim((string) ($offer->partner?->name ?? ''));
            if ($recipientName === '') {
                $recipientName = trim((string) ($offer->partner_name ?? ''));
            }
        }

        if ($email === '') {
            $email = trim((string)($offer->client_email ?: $offer->organization?->client?->email ?: $offer->organization?->email ?: $payment->email));
        }

        if ($recipientName === '') {
            $recipientName = trim((string)($offer->client_name ?: $offer->organization?->client?->name ?: $payment->name ?: ''));
        }

        if ($email === '') {
            Log::warning('ClientPaymentController: client/partner email is empty for payment verification link', [
                'payment_id' => $payment->id,
                'commercial_offer_id' => $offer->id,
                'organization_id' => $offer->organization_id,
            ]);
            return;
        }

        try {
            app(BrevoMailService::class)->sendWithView(
                to: $email,
                subject: 'Ссылка на оплату SHAMCRM',
                view: 'mail.payment_checkout_link',
                data: [
                    'recipientName' => $recipientName,
                    'payment' => $payment,
                    'offer' => $offer,
                    'providerLabel' => match ($provider) {
                        'alif' => 'Alif',
                        'payme' => 'Payme',
                        'click' => 'Click',
                        default => 'Octo Bank',
                    },
                    'checkoutUrl' => $verificationUrl,
                    'currency' => strtoupper((string)($offer->payable_currency ?: $offer->currency ?: '')),
                ],
                sendInternalCopy: false,
                logContext: [
                    'organization_id' => $offer->organization_id,
                    'client_id' => $offer->organization?->client_id,
                    'commercial_offer_id' => $offer->id,
                    'action' => $partnerId > 0 && $partnerId !== 11 ? 'payment_verification_link_email_partner' : 'payment_verification_link_email_client',
                ]
            );
        } catch (\Throwable $e) {
            Log::error('ClientPaymentController: failed to send payment verification link email', [
                'payment_id' => $payment->id,
                'commercial_offer_id' => $offer->id,
                'recipient' => $email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function handleOnlinePaymentWebhook(
        Payment $payment,
        bool $success,
        string $providerStatus,
        string $providerPaymentId,
        array $payload,
        Carbon $paidAt,
        ?string $paymentOrderNumber = null
    ): array {
        $this->updatePaymentFromWebhook($payment, $providerStatus, $providerPaymentId, $payload, $success ? $paidAt : null);

        if (!$success) {
            return [
                'success' => true,
                'processed' => false,
                'message' => 'Payment status is not successful',
            ];
        }

        $dispatch = null;

        DB::transaction(function () use ($payment, $paidAt, $paymentOrderNumber, &$dispatch) {
            /** @var CommercialOffer|null $offer */
            $offer = CommercialOffer::query()
                ->where('payment_id', $payment->id)
                ->lockForUpdate()
                ->first();

            if (!$offer) {
                return;
            }

            $alreadyPaid = (string)$offer->status === 'paid'
                || $offer->offerStatuses()->where('status', 'paid')->exists();

            if ($alreadyPaid) {
                return;
            }

            $organization = Organization::query()->find($offer->organization_id);
            $client = $organization?->client_id ? Client::query()->find($organization->client_id) : null;
            if ($client) {
                $client->update([
                    'is_active' => 1,
                    'is_demo' => 0,
                ]);
            }

            $this->syncClientPartnerFromPaidOffer($offer);

            /** @var CommercialOfferStatus $statusRecord */
            $statusRecord = $offer->offerStatuses()->create([
                'status' => 'paid',
                'status_date' => $paidAt->toDateString(),
                'payment_method' => 'card',
                'account_id' => null,
                'payment_order_number' => $paymentOrderNumber ?: null,
                'author_id' => null,
            ]);

            $offer->update([
                'status' => 'paid',
                'status_date' => $paidAt->toDateString(),
            ]);
            app(ClientDiscountService::class)->settle($offer);

            $dispatch = [
                'offer' => $offer->fresh(),
                'status' => $statusRecord->fresh(),
            ];
        });

        if (!$dispatch) {
            return [
                'success' => true,
                'processed' => false,
                'message' => 'Offer not found or already paid',
            ];
        }

        $this->dispatchPaidCommercialOfferEvent($dispatch['offer'], $dispatch['status']);

        return [
            'success' => true,
            'processed' => true,
            'message' => 'Payment registered',
        ];
    }

    private function updatePaymentFromWebhook(
        Payment $payment,
        string $providerStatus,
        string $providerPaymentId,
        array $payload,
        ?Carbon $paidAt
    ): void {
        $data = [];

        if (Schema::hasColumn('payments', 'provider_status')) {
            $data['provider_status'] = $providerStatus;
        }

        if ($providerPaymentId !== '' && Schema::hasColumn('payments', 'transaction_id')) {
            $data['transaction_id'] = $providerPaymentId;
        }

        if ($paidAt && Schema::hasColumn('payments', 'paid_at')) {
            $data['paid_at'] = $paidAt;
        }

        if (Schema::hasColumn('payments', 'webhook_payload')) {
            $data['webhook_payload'] = $payload;
        }

        if (!empty($data)) {
            $payment->forceFill($data)->save();
        }
    }

    private function dispatchPaidCommercialOfferEvent(CommercialOffer $offer, CommercialOfferStatus $status): void
    {
        $requestType = trim((string)($offer->request_type ?: 'connection'));

        if ($requestType === 'connection_extra_services') {
            CommercialOfferExtraServicesPaidStatusEvent::dispatch($offer, $status);
        } elseif ($requestType === 'renewal') {
            CommercialOfferRenewalPaidStatusEvent::dispatch($offer, $status);
        } elseif ($requestType === 'renewal_no_changes') {
            CommercialOfferRenewalNoChangePaidStatusEvent::dispatch($offer, $status);
        } else {
            CommercialOfferPaidStatusEvent::dispatch($offer, $status);
        }
    }

    private function syncClientPartnerFromPaidOffer(?CommercialOffer $offer): void
    {
        if (!$offer || !$offer->organization_id || !$offer->partner_id) {
            return;
        }

        $organization = Organization::query()
            ->with('client:id,partner_id')
            ->find((int)$offer->organization_id);

        $client = $organization?->client;
        if (!$client) {
            return;
        }

        $partnerId = (int)$offer->partner_id;
        // КП, созданное админом от себя, не переводит клиента на админа.
        $isPartner = User::query()->where('id', $partnerId)->whereRaw('LOWER(role) = ?', ['partner'])->exists();
        if (!$isPartner || (int)$client->partner_id === $partnerId) {
            return;
        }

        $client->partner_id = $partnerId;
        $client->save();
    }

    private function moneyToCents($value): int
    {
        $normalized = preg_replace('/\s+/', '', str_replace(',', '.', (string) $value));
        if ($normalized === '' || !preg_match('/^-?\d+(?:\.\d+)?$/', $normalized)) {
            throw new \Exception("OCTO: некорректный формат суммы: {$value}");
        }

        $isNegative = str_starts_with($normalized, '-');
        if ($isNegative) {
            $normalized = substr($normalized, 1);
        }

        [$wholePart, $fractionPart] = array_pad(explode('.', $normalized, 2), 2, '');
        $wholePart = ltrim($wholePart, '0');
        $whole = $wholePart === '' ? 0 : (int) $wholePart;

        $fraction = preg_replace('/\D+/', '', $fractionPart);
        $fraction = str_pad($fraction, 3, '0');
        $cents = (int) substr($fraction, 0, 2);
        $thirdDigit = (int) ($fraction[2] ?? '0');

        if ($thirdDigit >= 5) {
            $cents += 1;
            if ($cents >= 100) {
                $whole += 1;
                $cents = 0;
            }
        }

        $amount = ($whole * 100) + $cents;
        return $isNegative ? -$amount : $amount;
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

    private function toDecimal($value): float
    {
        if (is_array($value)) {
            return 0.0;
        }

        $normalized = preg_replace('/\s+/', '', str_replace(',', '.', (string) $value));
        if ($normalized === '' || !preg_match('/^-?\d+(?:\.\d+)?$/', $normalized)) {
            return 0.0;
        }

        return round((float) $normalized, 4);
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
