<?php

namespace App\Services\Site;

use App\Models\Currency;
use App\Models\Payment;
use App\Models\PaymentItem;
use App\Models\Tariff;
use App\Models\TariffCurrency;
use App\Services\CommercialOffers\CrmExtraUserPricing;
use App\Services\Payment\OnlineCheckoutLinkService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SitePaymentLinkService
{
    public function __construct(
        private readonly SiteOrganizationContextService $organizationContext,
    ) {
    }

    /**
     * @param  bool  $publicOnly  false: услуги без is_public тоже (внутренние вызовы, например Customer Success)
     */
    public function quote(array $payload, bool $includeTariff = true, bool $publicOnly = true): array
    {
        $context = $this->organizationContext->resolve((int) ($payload['organization_id'] ?? 0));
        $paymentType = $this->organizationContext->normalizePaymentType((string) ($payload['payment_type'] ?? ''));
        $this->organizationContext->assertPaymentTypeAllowed($context, $paymentType);

        $currency = $paymentType === 'visa' ? 'USD' : (string) $context['currency'];
        $asOfTs = $this->parseDateToTs($payload['date'] ?? null) ?? strtotime(date('Y-m-d'));
        $periodMonths = (int) $payload['period_months'];
        $extraUsers = max(0, (int) ($payload['extra_users'] ?? 0));
        $tariffId = (int) ($payload['tariff_id'] ?? 0);
        $requestedServices = $this->normalizeRequestedServices($payload['services'] ?? []);
        // 'crm' — цена доп. пользователя как в конструкторе КП CRM (цены организации и ступени, CrmExtraUserPricing).
        // Только для внутренних вызовов (Customer Success, $publicOnly = false); сайт и без флага — прежняя цена прайслиста.
        $crmOrganizationId = !$publicOnly && ($payload['extra_user_pricing'] ?? null) === 'crm' ? (int) $context['organization']->id : null;

        $items = $this->buildPayableItems(
            tariffId: $tariffId,
            requestedServices: $requestedServices,
            extraUsers: $extraUsers,
            periodMonths: $periodMonths,
            currency: $currency,
            asOfTs: $asOfTs,
            includeTariff: $includeTariff,
            publicOnly: $publicOnly,
            crmOrganizationId: $crmOrganizationId
        );

        if ($items === []) {
            throw ValidationException::withMessages([
                'services' => 'Нет позиций для оплаты. Проверьте тариф, услуги и что они публичные.',
            ]);
        }

        $sum = round(array_reduce($items, static fn (float $carry, array $item): float => $carry + (float) $item['price'], 0.0), 4);
        if ($sum <= 0) {
            throw ValidationException::withMessages([
                'sum' => 'Итоговая сумма должна быть больше 0.',
            ]);
        }

        return [
            'context' => $context,
            'payer' => $context['payer'],
            'payment_type' => $paymentType,
            'currency' => $currency,
            'period_months' => $periodMonths,
            'tariff_id' => $tariffId,
            'extra_users' => $extraUsers,
            'items' => $items,
            'sum' => $sum,
        ];
    }

    public function create(array $payload): array
    {
        $quote = $this->quote($payload);
        $context = $quote['context'];
        $payer = $quote['payer'];
        $paymentType = $quote['payment_type'];
        $currency = $quote['currency'];
        $periodMonths = $quote['period_months'];
        $items = $quote['items'];
        $sum = $quote['sum'];

        $storedPaymentType = $paymentType === 'visa' ? 'octo' : $paymentType;

        $payment = DB::transaction(function () use ($payer, $storedPaymentType, $sum, $items): Payment {
            $payment = Payment::query()->create([
                'name' => $payer['name'],
                'phone' => preg_replace('/\D+/', '', (string) $payer['phone']) ?: '',
                'email' => $payer['email'],
                'sum' => $sum,
                'payment_type' => $storedPaymentType,
            ]);

            foreach ($items as $item) {
                PaymentItem::query()->create([
                    'payment_id' => $payment->id,
                    'service_name' => $item['name'],
                    'price' => $item['price'],
                ]);
            }

            return $payment->fresh('paymentItems');
        });

        $paymentUrl = $paymentType === 'invoice'
            ? null
            : app(OnlineCheckoutLinkService::class)->createUrl($payment);

        return [
            'payment_id' => (int) $payment->id,
            'organization_id' => (int) $context['organization']->id,
            'payer' => $payer,
            'payment_type' => $paymentType,
            'currency' => $currency,
            'period_months' => $periodMonths,
            'sum' => $sum,
            'payment_url' => $paymentUrl,
            'redirect_url' => $paymentUrl,
            'items' => $items,
        ];
    }

    private function buildPayableItems(
        int $tariffId,
        array $requestedServices,
        int $extraUsers,
        int $periodMonths,
        string $currency,
        int $asOfTs,
        bool $includeTariff = true,
        bool $publicOnly = true,
        ?int $crmOrganizationId = null
    ): array {
        $items = [];
        $tariff = null;
        $includedByServiceId = [];

        if ($tariffId > 0) {
            // Внутренний вызов (Customer Success, $publicOnly = false): тариф клиента может быть непубличным (старый, особый).
            $tariff = $this->findPublicTariff($tariffId, true, $publicOnly);
            if ($includeTariff) {
                $monthly = $this->resolvePrice($tariff, $currency, $asOfTs);
                $discountPercent = $this->periodDiscountPercent($tariff, $periodMonths);
                $discountedMonthly = $this->money($monthly * (1 - $discountPercent / 100));
                $items[] = [
                    'id' => (int) $tariff->id,
                    'type' => 'tariff',
                    'name' => sprintf('Тариф "%s" (%d мес)', $tariff->name, $periodMonths),
                    'quantity' => 1,
                    'unit_price' => $discountedMonthly,
                    'price' => $this->money($discountedMonthly * $periodMonths),
                    'discount_percent' => $discountPercent,
                    'months' => $periodMonths,
                ];
            }

            foreach ($tariff->includedServices as $included) {
                $includedByServiceId[(int) $included->id] = [
                    'quantity' => max(1, (int) ($included->pivot?->quantity ?? 1)),
                    'is_paid' => (bool) ($included->pivot?->is_paid ?? false),
                    'can_increase' => (bool) $included->can_increase,
                ];
            }
        }

        if ($extraUsers > 0) {
            if (!$tariff) {
                throw ValidationException::withMessages([
                    'extra_users' => 'Доп. пользователей можно указать только вместе с тарифом.',
                ]);
            }

            $extraMonthly = $crmOrganizationId !== null
                ? $this->resolveCrmExtraUserPrice($tariff, $crmOrganizationId, $currency, $asOfTs, (int) ($tariff->user_count ?? 0) + $extraUsers)
                : $this->resolveExtraUserPrice($tariff, $currency, $asOfTs);
            $extraTariffId = $this->extraUserTariffId($tariff) ?: (int) $tariff->id;
            $items[] = [
                'id' => $extraTariffId,
                'type' => 'extra_users',
                'name' => sprintf('Доп. пользователи (×%d)', $extraUsers),
                'quantity' => $extraUsers,
                'unit_price' => $extraMonthly,
                'price' => $this->money($extraMonthly * $extraUsers * $periodMonths),
                'discount_percent' => 0,
                'months' => $periodMonths,
            ];
        }

        foreach ($requestedServices as $requested) {
            $service = $this->findPublicTariff((int) $requested['id'], false, $publicOnly);
            $quantity = max(1, (int) $requested['quantity']);
            $included = $includedByServiceId[(int) $service->id] ?? null;
            $chargeableQty = $quantity;

            if ($included && !$included['is_paid']) {
                if ($included['can_increase']) {
                    $chargeableQty = max(0, $quantity - (int) $included['quantity']);
                } else {
                    $chargeableQty = 0;
                }
            }

            if ($chargeableQty <= 0) {
                continue;
            }

            $unitPrice = $this->resolvePrice($service, $currency, $asOfTs);
            $isOneTime = (bool) ($service->is_one_time ?? false);
            $lineTotal = $isOneTime
                ? $unitPrice * $chargeableQty
                : $unitPrice * $chargeableQty * $periodMonths;

            $name = (string) $service->name;
            if ($chargeableQty > 1) {
                $name .= sprintf(' (×%d)', $chargeableQty);
            }

            $items[] = [
                'id' => (int) $service->id,
                'type' => 'service',
                'name' => $name,
                'quantity' => $chargeableQty,
                'unit_price' => $unitPrice,
                'price' => $this->money($lineTotal),
                'discount_percent' => 0,
                'months' => $isOneTime ? 1 : $periodMonths,
            ];
        }

        return $items;
    }

    private function findPublicTariff(int $id, bool $mustBeTariff, bool $publicOnly = true): Tariff
    {
        $tariff = Tariff::query()
            ->with([
                'prices.currency:id,symbol_code',
                'includedServices:id,name,is_tariff,is_extra_user,can_increase',
            ])
            ->find($id);

        if (!$tariff) {
            throw ValidationException::withMessages([
                $mustBeTariff ? 'tariff_id' : 'services' => 'Тариф или услуга не найдены.',
            ]);
        }

        if ($publicOnly && !(bool) ($tariff->is_public ?? false)) {
            throw ValidationException::withMessages([
                $mustBeTariff ? 'tariff_id' : 'services' => sprintf('«%s» недоступен для оплаты с сайта.', $tariff->name),
            ]);
        }

        if ((bool) $tariff->is_extra_user) {
            throw ValidationException::withMessages([
                'services' => 'Доп. пользователей передавайте в extra_users, а не в услугах.',
            ]);
        }

        if ($mustBeTariff && !(bool) $tariff->is_tariff) {
            throw ValidationException::withMessages([
                'tariff_id' => 'Указанный id не является тарифом.',
            ]);
        }

        if (!$mustBeTariff && (bool) $tariff->is_tariff) {
            throw ValidationException::withMessages([
                'services' => 'Тариф нужно передавать в tariff_id, а не в услугах.',
            ]);
        }

        return $tariff;
    }

    /** Цена услуги за месяц (или разовая) в валюте на дату по прайслисту; 0, если цены нет. */
    public function priceOrZero(Tariff $tariff, string $currency, ?int $asOfTs = null): float
    {
        try {
            return $this->resolvePrice($tariff, strtoupper($currency), $asOfTs ?? strtotime(date('Y-m-d')));
        } catch (ValidationException) {
            return 0.0;
        }
    }

    private function resolvePrice(Tariff $tariff, string $currency, int $asOfTs): float
    {
        $fromPrices = $this->pickActivePrice($tariff->prices, $currency, $asOfTs, ['', 'base']);
        if ($fromPrices > 0) {
            return $fromPrices;
        }

        $currencyId = $this->currencyIdByCode($currency);
        if ($currencyId > 0) {
            $fallback = TariffCurrency::query()
                ->where('tariff_id', $tariff->id)
                ->where('currency_id', $currencyId)
                ->value('tariff_price');
            $fallback = (float) $fallback;
            if ($fallback > 0) {
                return $this->money($fallback);
            }
        }

        throw ValidationException::withMessages([
            'currency' => sprintf('Нет цены в %s для «%s».', $currency, $tariff->name),
        ]);
    }

    private function extraUserTariffId(Tariff $tariff): ?int
    {
        $id = Tariff::query()
            ->where('is_extra_user', true)
            ->where('parent_tariff_id', $tariff->id)
            ->value('id');

        return $id ? (int) $id : null;
    }

    private function resolveExtraUserPrice(Tariff $tariff, string $currency, int $asOfTs): float
    {
        $extraService = Tariff::query()
            ->where('is_extra_user', true)
            ->where('parent_tariff_id', $tariff->id)
            ->with(['prices.currency:id,symbol_code'])
            ->first();

        if ($extraService) {
            $price = $this->pickActivePrice($extraService->prices, $currency, $asOfTs, ['', 'base']);
            if ($price > 0) {
                return $price;
            }
        }

        $price = $this->pickActivePrice($tariff->prices, $currency, $asOfTs, ['extra_user']);
        if ($price > 0) {
            return $price;
        }

        throw ValidationException::withMessages([
            'extra_users' => sprintf('Нет цены доп. пользователя в %s для тарифа «%s».', $currency, $tariff->name),
        ]);
    }

    /**
     * Как в КП доп. услуг CRM: ступень по «пользователи тарифа + добавляемые», иначе цена организации или общая.
     */
    private function resolveCrmExtraUserPrice(Tariff $tariff, int $organizationId, string $currency, int $asOfTs, int $totalUsers): float
    {
        $price = app(CrmExtraUserPricing::class)->unitPrice($tariff, $organizationId, $currency, $totalUsers, $asOfTs);
        if ($price > 0) {
            return $price;
        }

        throw ValidationException::withMessages([
            'extra_users' => sprintf('Нет цены доп. пользователя в %s для тарифа «%s» (всего пользователей: %d).', $currency, $tariff->name, $totalUsers),
        ]);
    }

    private function pickActivePrice(iterable $priceRows, string $currency, int $asOfTs, array $kinds): float
    {
        $best = null;

        foreach ($priceRows as $priceRow) {
            if (data_get($priceRow, 'organization_id') !== null) {
                continue;
            }

            $kind = mb_strtolower(trim((string) data_get($priceRow, 'kind', '')));
            if (!in_array($kind, $kinds, true)) {
                continue;
            }

            $code = strtoupper(trim((string) data_get($priceRow, 'currency.symbol_code', '')));
            if ($code !== $currency) {
                continue;
            }

            $startTs = $this->parseDateToTs(data_get($priceRow, 'start_date'));
            $endTs = $this->parseDateToTs(data_get($priceRow, 'date'));
            if ($startTs !== null && $startTs > $asOfTs) {
                continue;
            }
            if ($endTs !== null && $endTs < $asOfTs) {
                continue;
            }

            $sum = $this->money(data_get($priceRow, 'sum', 0));
            if ($sum <= 0) {
                continue;
            }

            $startScore = $startTs ?? 0;
            $endScore = $endTs ?? PHP_INT_MAX;
            if (
                $best === null
                || $startScore > $best['start']
                || ($startScore === $best['start'] && $endScore >= $best['end'])
            ) {
                $best = ['start' => $startScore, 'end' => $endScore, 'sum' => $sum];
            }
        }

        return $best['sum'] ?? 0.0;
    }

    /** Скидка за оплату 12 месяцев. На базовом тарифе её нет — так же считает фронт (cpGenerator.js). */
    private function periodDiscountPercent(Tariff $tariff, int $periodMonths): int
    {
        return $periodMonths === 12 && !$tariff->isBaseTariff() ? 15 : 0;
    }

    private function normalizeRequestedServices(mixed $services): array
    {
        if (!is_array($services)) {
            return [];
        }

        $normalized = [];
        foreach ($services as $row) {
            if (is_numeric($row)) {
                $id = (int) $row;
                $quantity = 1;
            } elseif (is_array($row)) {
                $id = (int) ($row['id'] ?? $this->extractIdFromKey((string) ($row['key'] ?? $row['service_key'] ?? '')));
                $quantity = max(1, (int) ($row['quantity'] ?? $row['channels'] ?? 1));
            } elseif (is_string($row)) {
                $id = $this->extractIdFromKey($row);
                $quantity = 1;
            } else {
                continue;
            }

            if ($id <= 0) {
                continue;
            }

            $normalized[] = [
                'id' => $id,
                'quantity' => $quantity,
            ];
        }

        return $normalized;
    }

    private function extractIdFromKey(string $key): int
    {
        if (preg_match('/(?:tariff|service)-(\d+)/', trim($key), $matches) === 1) {
            return (int) $matches[1];
        }

        return ctype_digit(trim($key)) ? (int) $key : 0;
    }

    private function currencyIdByCode(string $code): int
    {
        return (int) Currency::query()
            ->whereRaw('UPPER(symbol_code) = ?', [strtoupper($code)])
            ->value('id');
    }

    private function parseDateToTs(mixed $value): ?int
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $ts = strtotime($raw);
        if ($ts !== false) {
            return $ts;
        }

        foreach (['Y-m-d', 'd.m.Y', 'd/m/Y', 'd-m-Y'] as $format) {
            $dt = \DateTime::createFromFormat($format, $raw);
            if ($dt instanceof \DateTime) {
                return $dt->getTimestamp();
            }
        }

        return null;
    }

    private function money(mixed $value): float
    {
        return round((float) str_replace(',', '.', (string) $value), 4);
    }
}
