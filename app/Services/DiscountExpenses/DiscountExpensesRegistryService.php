<?php

namespace App\Services\DiscountExpenses;

use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\DiscountExpense;
use App\Services\Discounts\ClientDiscountService;
use App\Support\CurrencyResolver;
use App\Support\RegistryDateTimeResolver;
use Illuminate\Support\Facades\DB;

class DiscountExpensesRegistryService
{
    public function __construct(private readonly ClientDiscountService $clientDiscounts)
    {
    }

    public function register(CommercialOffer $offer, CommercialOfferStatus $status): void
    {
        if ((string) $status->status !== 'paid') {
            return;
        }

        $requestType = (string) ($offer->request_type ?: 'connection');
        if (!in_array($requestType, ['connection', 'connection_extra_services', 'renewal', 'renewal_no_changes'], true)) {
            return;
        }

        $offer->loadMissing(['items.tariff:id,is_external']);

        DB::transaction(function () use ($offer, $status) {

            foreach ($offer->items as $item) {
                if ($this->isExternalItem($item)) {
                    continue;
                }

                $discountPercent = round(max(0, (float) $item->discount_percent), 2);
                if ($discountPercent <= 0) {
                    continue;
                }

                $currencyId = CurrencyResolver::idFromCode((string) $offer->currency);
                $discountedAmount = $this->resolveDiscountedAmount($item);
                if ($discountedAmount <= 0) {
                    continue;
                }

                $originalAmount = $this->calculateOriginalAmount($discountedAmount, $discountPercent);
                $discountAmount = round(max(0, $originalAmount - $discountedAmount), 4);
                if ($discountAmount <= 0) {
                    continue;
                }

                $resolvedTariffId = $item->tariff_id ? (int) $item->tariff_id : ($offer->tariff_id ? (int) $offer->tariff_id : null);
                if ($resolvedTariffId === null) {
                    continue;
                }

                $attributes = [
                    'date' => RegistryDateTimeResolver::resolve($offer, $status),
                    'client_id' => (int) $offer->organization_id,
                    'partner_id' => $offer->partner_id ? (int) $offer->partner_id : null,
                    'tariff_id' => $resolvedTariffId,
                    'discount_amount' => $discountAmount,
                    'original_amount' => $originalAmount,
                    'discount_percent' => $discountPercent,
                    'currency_id' => $currencyId,
                ];

                DiscountExpense::query()->updateOrCreate($attributes, $attributes);
            }

            $this->registerClientDiscount($offer, $status);
        });
    }

    /** Скидка из раздела «Скидки клиентам»: списываем резерв и показываем её расходом рядом со скидкой за период. */
    private function registerClientDiscount(CommercialOffer $offer, CommercialOfferStatus $status): void
    {
        $discount = $offer->clientDiscount();
        if ($discount === null) {
            return;
        }
        $this->clientDiscounts->settle($offer);

        $tariffId = (int) ($offer->tariff_id ?: $offer->items->first()?->tariff_id);
        if ($tariffId <= 0) {
            return;
        }
        $attributes = [
            'date' => RegistryDateTimeResolver::resolve($offer, $status),
            'client_id' => (int) $offer->organization_id,
            'partner_id' => $offer->partner_id ? (int) $offer->partner_id : null,
            'tariff_id' => $tariffId,
            'discount_amount' => round($discount['amount'], 4),
            'original_amount' => round($discount['base'], 4),
            'discount_percent' => round($discount['amount'] / $discount['base'] * 100, 2),
            'currency_id' => CurrencyResolver::idFromCode($discount['currency']),
        ];

        DiscountExpense::query()->updateOrCreate($attributes, $attributes);
    }

    private function resolveDiscountedAmount($item): float
    {
        $itemTotal = (float) $item->total_price;
        return $itemTotal > 0 ? round($itemTotal, 4) : 0.0;
    }

    private function calculateOriginalAmount(float $discountedAmount, float $discountPercent): float
    {
        if ($discountPercent <= 0 || $discountPercent >= 100) {
            return round($discountedAmount, 4);
        }

        $coefficient = 1 - ($discountPercent / 100);
        if ($coefficient <= 0) {
            return round($discountedAmount, 4);
        }

        return round($discountedAmount / $coefficient, 4);
    }

    private function isExternalItem($item): bool
    {
        return (bool) ($item?->tariff?->is_external ?? false);
    }


}
