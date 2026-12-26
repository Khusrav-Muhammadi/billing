<?php

namespace App\Services\Payment;

use App\Exceptions\CheckoutUnavailableException;
use App\Exceptions\CurrencyRateMissingException;
use App\Models\CommercialOffer;
use App\Services\Currency\CurrencyConverter;

/**
 * В какой валюте провайдер списывает деньги и сколько это от цены КП.
 *
 * Цена, позиции и баланс КП остаются в валюте клиента (currency, grand_total). Для карты меняется только сумма
 * к оплате: payable_currency, payable_total, conversion_rate. Один расчёт для CRM, админки, партнёров и ИИ-счёта.
 */
class CardPaymentCurrencyService
{
    /** Ключ в commercial_offers.snapshot: сумма к оплате до пересчёта под карту. */
    public const SNAPSHOT_KEY = 'payable_before_card';

    public function __construct(private readonly CurrencyConverter $converter)
    {
    }

    /** Единственная валюта, которую принимает провайдер; null — любая валюта КП (счёт, наличные). */
    public static function providerCurrency(string $paymentType): ?string
    {
        return match (strtolower(trim($paymentType))) {
            'octo', 'visa' => 'USD',
            'alif', 'payme', 'click' => 'UZS',
            default => null,
        };
    }

    /**
     * Позиции оплаты в валюте провайдера. Каждая позиция округляется до центов, итог — их сумма,
     * поэтому корзина Octo всегда сходится с суммой платежа.
     *
     * @param  list<array<string, mixed>>  $items  у каждой позиции price в валюте $currency
     * @return array{items: list<array<string, mixed>>, total: float, currency: string, conversion_rate: ?float}
     *
     * @throws CurrencyRateMissingException
     */
    public function convertItems(array $items, string $currency, string $paymentType): array
    {
        $from = CurrencyConverter::code($currency);
        $to = self::providerCurrency($paymentType) ?? $from;
        $total = fn (array $rows): float => round(array_sum(array_map(static fn (array $i): float => (float) $i['price'], $rows)), 4);

        if ($from === $to) {
            return ['items' => $items, 'total' => $total($items), 'currency' => $from, 'conversion_rate' => null];
        }

        $rate = $this->converter->requireRate($from, $to);
        $converted = array_map(static function (array $item) use ($rate): array {
            $price = (float) $item['price'];
            $item['price'] = $price > 0 ? max(0.01, round($price * $rate, 2)) : 0.0;

            return $item;
        }, $items);

        return ['items' => $converted, 'total' => $total($converted), 'currency' => $to, 'conversion_rate' => $rate];
    }

    /**
     * Сумма к оплате, как её сохранили в КП, до пересчёта под карту.
     *
     * @return array{currency: string, total: float, conversion_rate: ?float}
     */
    public function basePayable(CommercialOffer $offer): array
    {
        $saved = is_array($offer->snapshot) ? ($offer->snapshot[self::SNAPSHOT_KEY] ?? null) : null;
        if (is_array($saved) && ($saved['currency'] ?? '') !== '') {
            return [
                'currency' => (string) $saved['currency'],
                'total' => (float) $saved['total'],
                'conversion_rate' => $saved['conversion_rate'] !== null ? (float) $saved['conversion_rate'] : null,
            ];
        }

        return [
            'currency' => CurrencyConverter::code($offer->payable_currency ?: $offer->currency),
            'total' => (float) $offer->payable_total,
            'conversion_rate' => $offer->conversion_rate !== null ? (float) $offer->conversion_rate : null,
        ];
    }

    /**
     * Готовит КП к выбранному способу оплаты и возвращает позиции в валюте списания.
     * Повторный вызов считает от исходной суммы, поэтому курс не накладывается дважды, а счёт после карты
     * снова выставляется в валюте КП.
     *
     * @param  list<array<string, mixed>>  $items  позиции в валюте basePayable()
     * @return array{items: list<array<string, mixed>>, total: float, currency: string}
     */
    public function applyToOffer(CommercialOffer $offer, string $paymentType, array $items): array
    {
        $base = $this->basePayable($offer);
        $required = self::providerCurrency($paymentType);
        if ($required !== null && $required !== 'USD' && $base['currency'] !== $required) {
            throw new CheckoutUnavailableException(sprintf('Этот способ оплаты принимает только %s, а сумма КП в %s.', $required, $base['currency']));
        }

        $result = $this->convertItems($items, $base['currency'], $paymentType);
        $converted = $result['currency'] !== $base['currency'];
        $offerCurrency = CurrencyConverter::code($offer->currency);

        $snapshot = is_array($offer->snapshot) ? $offer->snapshot : [];
        unset($snapshot[self::SNAPSHOT_KEY]);
        if ($converted) {
            $snapshot[self::SNAPSHOT_KEY] = $base;
        }

        $offer->forceFill([
            'payable_currency' => $result['currency'],
            'payable_total' => $converted ? $result['total'] : $base['total'],
            'conversion_rate' => match (true) {
                !$converted => $base['conversion_rate'],
                $offerCurrency === $result['currency'] => null,
                default => $this->converter->requireRate($offerCurrency, $result['currency']),
            },
            'snapshot' => $snapshot !== [] ? $snapshot : null,
        ])->save();

        return ['items' => $result['items'], 'total' => $converted ? $result['total'] : round($base['total'], 2), 'currency' => $result['currency']];
    }

    /**
     * Сумма к оплате при сохранении КП. Браузер присылает её в своей валюте и по своему курсу; если валюта КП
     * на сервере другая (например, партнёр взят из карточки клиента) или курс не сходится, считаем заново.
     *
     * @return array{payable_total: float, conversion_rate: ?float}
     */
    public function normalizeSaved(string $offerCurrency, string $payableCurrency, string $sentCurrency, float $sentTotal, ?float $sentRate, ?string $pricingDate): array
    {
        $offerCurrency = CurrencyConverter::code($offerCurrency);
        $payableCurrency = CurrencyConverter::code($payableCurrency);
        $sentCurrency = CurrencyConverter::code($sentCurrency);

        if ($offerCurrency === $payableCurrency) {
            $total = $sentCurrency === $payableCurrency
                ? $sentTotal
                : round($sentTotal * $this->rateAt($sentCurrency, $payableCurrency, $pricingDate), 2);

            return ['payable_total' => $total, 'conversion_rate' => null];
        }

        $rate = $this->rateAt($offerCurrency, $payableCurrency, $pricingDate);
        if ($sentCurrency !== $payableCurrency) {
            $total = round($sentTotal * $this->rateAt($sentCurrency, $payableCurrency, $pricingDate), 2);
        } elseif ($sentRate !== null && $sentRate > 0 && abs($sentRate / $rate - 1) > 0.005) {
            $total = round($sentTotal / $sentRate * $rate, 2);
        } else {
            $total = $sentTotal;
        }

        return ['payable_total' => $total, 'conversion_rate' => $rate];
    }

    /**
     * Для экрана оплаты: в какой валюте спишет карта и по какому курсу. null — пересчёта нет.
     *
     * @return array{currency: string, rate: ?float, price_per_unit: ?float}|null
     */
    public function describe(string $currency, string $paymentType): ?array
    {
        $from = CurrencyConverter::code($currency);
        $to = self::providerCurrency($paymentType);
        if ($to === null || $to === $from) {
            return null;
        }
        $rate = $this->converter->rate($from, $to);

        return [
            'currency' => $to,
            'rate' => $rate !== null ? round($rate, 10) : null,
            'price_per_unit' => $rate !== null ? round(1 / $rate, 6) : null,
        ];
    }

    /** Курс на дату цен КП, а если на неё курса ещё не было — текущий. */
    private function rateAt(string $from, string $to, ?string $date): float
    {
        return ($date ? $this->converter->rate($from, $to, $date) : null) ?? $this->converter->requireRate($from, $to);
    }
}
