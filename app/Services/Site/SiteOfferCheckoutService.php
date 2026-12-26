<?php

namespace App\Services\Site;

use App\Exceptions\CheckoutUnavailableException;
use App\Exceptions\CurrencyRateMissingException;
use App\Models\Ai\AiBalance;
use App\Models\CommercialOffer;
use App\Models\ConnectedClientServices;
use App\Models\Currency;
use App\Models\Payment;
use App\Models\PaymentItem;
use App\Models\Tariff;
use App\Services\Ai\CommercialOfferAiItemsSync;
use App\Services\Currency\CurrencyConverter;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Payment\CardPaymentCurrencyService;
use App\Services\Payment\OnlineCheckoutLinkService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SiteOfferCheckoutService
{
    public function __construct(
        private readonly SitePaymentLinkService $cart,
        private readonly SiteOrganizationContextService $organizationContext,
        private readonly CardPaymentCurrencyService $cardCurrency,
        private readonly CommercialOfferAiItemsSync $aiItems,
        private readonly ClientDiscountService $discounts,
    ) {
    }

    /**
     * Оплата из CRM и с сайта. Новый клиент подключает тариф. Действующему тариф второй раз не продаём:
     * новое подключение заменило бы его услуги, и купленные раньше пакеты пропали бы.
     */
    public function connection(array $payload): array
    {
        $organization = $this->organizationContext->resolve((int) ($payload['organization_id'] ?? 0))['organization'];
        $activeTariffId = $organization->client?->is_demo ? null : $this->activeTariffId((int) $organization->id);
        if ($activeTariffId === null) {
            return $this->checkout($payload, 'connection', true);
        }

        // «Подключить доп. услуги»: тариф тот же, пользователей экран не спрашивает, выбраны только услуги.
        $addsServices = (int) ($payload['tariff_id'] ?? 0) === $activeTariffId
            && (int) ($payload['extra_users'] ?? 0) === 0
            && array_filter((array) ($payload['services'] ?? [])) !== [];

        return $addsServices && $organization->has_access ? $this->extraServices($payload) : $this->renewal($payload);
    }

    public function renewal(array $payload): array
    {
        $organizationId = (int) ($payload['organization_id'] ?? 0);
        $activeTariffId = $this->assertHasActiveTariff($organizationId);

        // Оплата продления пересоздаёт услуги клиента по этому КП. Чего здесь нет, то отключится,
        // поэтому купленные пакеты добавляем сами, а не ждём их от фронта.
        return $this->checkoutFromQuote(
            $this->cart->quote($payload, true, true, $this->connectedPacks($organizationId, $activeTariffId)),
            'renewal'
        );
    }

    /**
     * Действующие пакеты клиента для продления: без тарифа, доп. пользователей (их число приходит в extra_users),
     * разовых и внешних услуг.
     *
     * @return array<int, array{quantity: int, monthly_price: ?float}>
     */
    private function connectedPacks(int $organizationId, int $activeTariffId): array
    {
        $currencyCode = (string) $this->organizationContext->resolve($organizationId)['currency'];
        $includedFree = [];
        foreach (Tariff::query()->with('includedServices:id,can_increase')->find($activeTariffId)?->includedServices ?? [] as $service) {
            if ((bool) $service->can_increase && !(bool) ($service->pivot?->is_paid ?? false)) {
                $includedFree[(int) $service->id] = max(1, (int) ($service->pivot?->quantity ?? 1));
            }
        }

        $packs = [];
        $rows = ConnectedClientServices::query()
            ->where('client_id', $organizationId)
            ->where('status', true)
            ->whereNull('deactivated_at')
            ->with(['tariff:id,is_tariff,is_extra_user,is_one_time,is_external', 'offerCurrency:id,symbol_code'])
            ->orderBy('id')
            ->get();
        foreach ($rows as $row) {
            $service = $row->tariff;
            if (!$service || $service->is_tariff || $service->is_extra_user || $service->is_one_time || $service->is_external) {
                continue;
            }

            $id = (int) $service->id;
            $quantity = max(1, (int) $row->quantity);
            $sameCurrency = CurrencyConverter::code($row->offerCurrency?->symbol_code) === $currencyCode;
            $packs[$id] ??= ['quantity' => $includedFree[$id] ?? 0, 'monthly_price' => null];
            $packs[$id]['quantity'] += $quantity;
            if ($sameCurrency && (float) $row->service_total_amount > 0) {
                $packs[$id]['monthly_price'] = round((float) $row->service_total_amount / $quantity, 4);
            }
        }

        return $packs;
    }

    /**
     * @param  bool  $publicOnly  false: внутренний вызов (Customer Success), услуги без is_public тоже
     */
    public function extraServices(array $payload, bool $publicOnly = true): array
    {
        $organizationId = (int) ($payload['organization_id'] ?? 0);
        $tariffId = $this->assertHasActiveTariff($organizationId);
        $this->assertNotConnected($organizationId, $payload['services'] ?? []);
        $payload['tariff_id'] = $tariffId;
        $payload['extra_users'] = (int) ($payload['extra_users'] ?? 0);

        return $this->checkout($payload, 'connection_extra_services', false, $publicOnly);
    }

    /** Склад или SMS подключаются один раз: второй раз за них не берём. */
    private function assertNotConnected(int $organizationId, mixed $services): void
    {
        $ids = array_map(static fn (mixed $row): int => (int) (is_array($row) ? ($row['id'] ?? 0) : $row), is_array($services) ? $services : []);
        $names = Tariff::query()
            ->whereKey(array_filter($ids))
            ->where('can_increase', false)
            ->whereIn('id', ConnectedClientServices::query()->select('tariff_id')->where('client_id', $organizationId)->where('status', true)->whereNull('deactivated_at'))
            ->pluck('name');

        if ($names->isNotEmpty()) {
            throw ValidationException::withMessages(['services' => 'Уже подключено: ' . $names->implode(', ') . '.']);
        }
    }

    public function aiTopUp(array $payload): array
    {
        $context = $this->organizationContext->resolve((int) ($payload['organization_id'] ?? 0));
        $paymentType = $this->organizationContext->normalizePaymentType((string) ($payload['payment_type'] ?? ''));
        $this->organizationContext->assertPaymentTypeAllowed($context, $paymentType);

        $amount = round((float) ($payload['amount'] ?? 0), 4);
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Сумма должна быть больше 0.',
            ]);
        }

        $organization = $context['organization'];
        $payer = $context['payer'];
        // Клиент вводит сумму в валюте ИИ-счёта. Карта спишет её в USD по курсу, на счёт придёт исходная сумма.
        $currency = $this->ensureAiBalance((int) $organization->id, (string) $context['currency']);

        $payload['period_months'] = 1;
        $payload['extra_users'] = 0;
        $payload['tariff_id'] = 0;

        $quote = [
            'context' => $context,
            'payer' => $payer,
            'payment_type' => $paymentType,
            'currency' => $currency,
            'period_months' => 1,
            'tariff_id' => 0,
            'extra_users' => 0,
            'items' => [[
                'id' => 0,
                'type' => 'ai_topup',
                'name' => 'Пополнение ИИ-счёта',
                'quantity' => 1,
                'unit_price' => $amount,
                'price' => $amount,
                'discount_percent' => 0,
                'months' => 1,
            ]],
            'sum' => $amount,
        ];

        return $this->checkoutFromQuote($quote, 'ai_topup');
    }

    private function checkout(array $payload, string $requestType, bool $includeTariff, bool $publicOnly = true): array
    {
        // Ссылку из Customer Success клиент не создавал сам, поэтому его следующая оплата в CRM скидку у неё не забирает.
        return $this->checkoutFromQuote($this->cart->quote($payload, $includeTariff, $publicOnly), $requestType, clientCheckout: $publicOnly);
    }

    private function checkoutFromQuote(array $quote, string $requestType, bool $clientCheckout = true): array
    {
        $context = $quote['context'];
        $organization = $context['organization'];
        $payer = $quote['payer'];
        $paymentType = $quote['payment_type'];
        $currency = $quote['currency'];
        $periodMonths = $quote['period_months'];
        $items = $quote['items'];
        $sum = $quote['sum'];
        $storedPaymentType = $paymentType === 'visa' ? 'octo' : $paymentType;
        // Цена, позиции и баланс — в валюте клиента; к оплате — в валюте карты. Нет курса — оплату не создаём.
        try {
            $charge = $this->cardCurrency->convertItems($items, $currency, $storedPaymentType);
        } catch (CurrencyRateMissingException $e) {
            throw $this->rateMissing((int) $organization->id, $e);
        }

        $createOffer = function () use (
            $organization,
            $payer,
            $quote,
            $requestType,
            $paymentType,
            $storedPaymentType,
            $currency,
            $periodMonths,
            $items,
            $sum,
            $charge,
            $clientCheckout
        ) {
            $offer = new CommercialOffer();
            $offer->fill([
                'organization_id' => $organization->id,
                'partner_id' => null,
                'tariff_id' => $quote['tariff_id'] ?: null,
                'created_by' => null,
                'status' => 'pending',
                'request_type' => $requestType,
                'saved_at' => now(),
                'locked_at' => now(),
                'status_date' => now()->toDateString(), // «Дата операции» в списке подключений
                'pricing_date' => now()->toDateString(),
                'currency' => $currency,
                'payable_currency' => $charge['currency'],
                'card_payment_type' => CardPaymentCurrencyService::providerCurrency($storedPaymentType) === 'UZS' ? 'alif' : 'octo',
                'period_months' => $periodMonths,
                'extra_users' => $quote['extra_users'],
                'client_name' => $payer['name'],
                'client_phone' => $payer['phone'],
                'client_email' => $payer['email'],
                'partner_name' => null,
                'partner_phone' => null,
                'partner_email' => null,
                'payer_type' => 'client',
                'original_total' => $sum,
                'monthly_total' => $periodMonths > 0 ? round($sum / $periodMonths, 4) : $sum,
                'period_total' => $sum,
                'grand_total' => $sum,
                'payable_total' => $charge['total'],
                'conversion_rate' => $charge['conversion_rate'],
            ]);
            $offer->save();

            foreach ($items as $item) {
                $tariffId = (int) ($item['id'] ?? 0);
                if ($tariffId <= 0) {
                    continue;
                }

                $offer->items()->create([
                    'tariff_id' => $tariffId,
                    'quantity' => max(1, (int) $item['quantity']),
                    'unit_price' => $item['unit_price'],
                    'months' => max(1, (int) ($item['months'] ?? $periodMonths)),
                    'discount_percent' => 0,
                    'partner_percent' => 0,
                    'total_price' => $item['price'],
                ]);
            }

            $aiRows = array_values(array_filter(array_column($items, 'ai')));
            if ($aiRows !== []) {
                $tariff = $quote['tariff_id'] ? Tariff::query()->find($quote['tariff_id']) : null;
                $this->aiItems->sync($offer, ['ai_items' => $aiRows], $organization, (bool) $tariff?->isBaseTariff());
            }

            $discount = $this->discounts->apply($offer, $clientCheckout, ['currency' => $currency, 'total' => (float) $sum, 'conversion_rate' => null]);
            if ($discount !== null) {
                if ($discount['payable'] <= 0) {
                    throw ValidationException::withMessages(['discount' => 'Скидка полностью покрывает эту сумму, платить не нужно. Напишите в поддержку: менеджер подключит услуги без оплаты.']);
                }
                $charge = $this->cardCurrency->applyToOffer($offer, $storedPaymentType, ClientDiscountService::scaleItems($items, $discount['payable'])) + $charge;
            }

            $payment = Payment::query()->create([
                'name' => $payer['name'],
                'phone' => preg_replace('/\D+/', '', (string) $payer['phone']) ?: '',
                'email' => $payer['email'],
                'sum' => $charge['total'],
                'payment_type' => $storedPaymentType,
                'commercial_offer_id' => $offer->id,
            ]);

            foreach ($charge['items'] as $item) {
                PaymentItem::query()->create([
                    'payment_id' => $payment->id,
                    'service_name' => $item['name'],
                    'price' => $item['price'],
                ]);
            }

            $offer->forceFill([
                'payment_id' => $payment->id,
            ])->save();

            $offer->offerStatuses()->create([
                'status' => 'pending',
                'status_date' => now()->toDateString(),
                'payment_method' => $paymentType === 'invoice' ? 'invoice' : 'card',
                'author_id' => null,
            ]);

            return [
                'offer' => $offer,
                'payment' => $payment,
                'charge' => $charge,
                'discount' => $discount,
            ];
        };
        try {
            $result = DB::transaction($createOffer);
        } catch (CheckoutUnavailableException $e) {
            throw ValidationException::withMessages(['discount' => $e->getMessage()]);
        } catch (CurrencyRateMissingException $e) {
            throw $this->rateMissing((int) $organization->id, $e);
        }
        $charge = $result['charge'];

        $payment = $result['payment']->fresh('paymentItems');
        $publicUrl = url('/payment/' . $payment->id);

        // Ссылки Octo, Payme и Click создаются при нажатии «Перейти к оплате» (PaymentVerificationController):
        // Octo живёт 15 минут, а Payme и Click принимают только последнее неоплаченное КП.
        if ($storedPaymentType === 'alif') {
            $result['offer']->forceFill([
                'payment_link' => app(OnlineCheckoutLinkService::class)->createUrl($payment, $charge['currency']),
            ])->save();
        }

        return [
            'offer_id' => (int) $result['offer']->id,
            'payment_id' => (int) $payment->id,
            'organization_id' => (int) $organization->id,
            'request_type' => $requestType,
            // payer (имя, телефон, email организации) не отдаём: токен сайта публичный, и по любому
            // organization_id из ответа читались контакты клиента. Фронт CRM берёт только payment_url.
            'payment_type' => $paymentType,
            // currency и sum — сколько спишется; price_* — цена в валюте клиента до пересчёта.
            'currency' => $charge['currency'],
            'period_months' => $periodMonths,
            'sum' => $charge['total'],
            'price_currency' => $currency,
            'price_sum' => $sum,
            'conversion_rate' => $charge['conversion_rate'],
            'payment_url' => $publicUrl,
            'redirect_url' => $publicUrl,
            'items' => array_map(static fn (array $item): array => array_diff_key($item, ['ai' => true]), $charge['items']),
            // Скидка клиента в валюте цены. Без скидки ключа нет.
        ] + ($result['discount'] !== null ? ['discount' => ['amount' => $result['discount']['amount'], 'currency' => $result['discount']['currency']]] : []);
    }

    private function rateMissing(int $organizationId, CurrencyRateMissingException $e): ValidationException
    {
        Log::error('Site checkout: currency rate is missing', ['organization_id' => $organizationId, 'error' => $e->getMessage()]);

        return ValidationException::withMessages(['currency' => 'Оплата картой временно недоступна: нет курса валюты. Напишите в поддержку.']);
    }

    private function assertHasActiveTariff(int $organizationId): int
    {
        $context = $this->organizationContext->resolve($organizationId);
        $tariffId = $this->activeTariffId((int) $context['organization']->id);

        if ($tariffId === null) {
            throw ValidationException::withMessages([
                'organization_id' => 'У организации нет активного тарифа. Сначала оформите подключение.',
            ]);
        }

        return $tariffId;
    }

    /** Действующий тариф организации, к которому подключаются доп. услуги и доп. пользователи; null — тарифа нет. */
    public function activeTariffId(int $organizationId): ?int
    {
        $row = ConnectedClientServices::query()
            ->where('client_id', $organizationId)
            ->where('status', true)
            ->whereNull('deactivated_at')
            ->whereHas('tariff', function ($query) {
                $query->where('is_tariff', true)
                    ->where(function ($inner) {
                        $inner->whereNull('is_extra_user')->orWhere('is_extra_user', false);
                    });
            })
            ->orderByDesc('id')
            ->first(['id', 'tariff_id']);

        return $row ? (int) $row->tariff_id : null;
    }

    /** @return string валюта ИИ-счёта: счёт мог быть открыт раньше и в другой валюте, чем валюта страны */
    private function ensureAiBalance(int $organizationId, string $currencyCode): string
    {
        $currencyId = (int) Currency::query()
            ->whereRaw('UPPER(symbol_code) = ?', [strtoupper($currencyCode)])
            ->value('id');

        if ($currencyId <= 0) {
            throw ValidationException::withMessages([
                'organization_id' => 'Не удалось определить валюту для ИИ-баланса.',
            ]);
        }

        $balance = AiBalance::query()->firstOrCreate(
            ['organization_id' => $organizationId],
            [
                'currency_id' => $currencyId,
                'limited_balance' => 0,
                'ai_balance' => 0,
                'is_agent_enabled' => false,
            ]
        );

        return CurrencyConverter::code(Currency::query()->whereKey($balance->currency_id)->value('symbol_code')) ?: strtoupper($currencyCode);
    }
}
