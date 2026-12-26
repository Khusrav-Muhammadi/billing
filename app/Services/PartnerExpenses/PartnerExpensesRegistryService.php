<?php

namespace App\Services\PartnerExpenses;

use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\PartnerProcent;
use App\Models\PartnerExpense;
use App\Models\Tariff;
use App\Support\CurrencyResolver;
use App\Support\RegistryDateTimeResolver;
use Illuminate\Support\Facades\DB;

class PartnerExpensesRegistryService
{
    public function register(CommercialOffer $offer, CommercialOfferStatus $status): void
    {
        if ((string) $status->status !== 'paid') {
            return;
        }

        if (!$offer->partner_id) {
            return;
        }

        $requestType = (string) ($offer->request_type ?: 'connection');
        if (!in_array($requestType, ['connection', 'connection_extra_services', 'renewal', 'renewal_no_changes'], true)) {
            return;
        }

        $offer->loadMissing(['items.tariff:id,is_external,is_one_time', 'aiItem']);
        // Комиссия — с оплаченной суммы: скидка клиента уменьшает её в той же доле, что и скидка за период.
        $paidShare = $offer->clientDiscount()['factor'] ?? 1.0;

        DB::transaction(function () use ($offer, $status, $requestType, $paidShare) {

            foreach ($offer->items as $item) {
                if ($this->isExternalItem($item)) {
                    continue;
                }

                $partnerPercent = $this->resolvePartnerPercent($offer, $item, $status);

                if ($partnerPercent <= 0) {
                    continue;
                }

                $currencyId = CurrencyResolver::idFromCode((string) $offer->currency);
                $grossAmount = $this->resolveDiscountedAmount($item) * $paidShare;
                if ($grossAmount <= 0) {
                    continue;
                }

                // Partner percent is a commission share, not a discount for the client.
                // `total_price` already contains the amount paid by the client (after period discount, if any).
                $originalAmount = round($grossAmount, 4);
                $partnerAmount = round(max(0, $originalAmount * ($partnerPercent / 100)), 4);
                if ($partnerAmount <= 0) {
                    continue;
                }

                $resolvedTariffId = $item->tariff_id ? (int) $item->tariff_id : ($offer->tariff_id ? (int) $offer->tariff_id : null);
                if ($resolvedTariffId === null) {
                    continue;
                }

                $attributes = [
                    'partner_id' => (int) $offer->partner_id,
                    'client_id' => (int) $offer->organization_id,
                    'date' => RegistryDateTimeResolver::resolve($offer, $status),
                    'tariff_id' => $resolvedTariffId,
                    'partner_amount' => $partnerAmount,
                    'original_amount' => $originalAmount,
                    'partner_percent' => $partnerPercent,
                    'currency_id' => $currencyId,
                    'request_type' => $requestType,
                ];

                PartnerExpense::query()->updateOrCreate($attributes, $attributes);
            }

            $this->registerAiPartnerExpense($offer, $status, $requestType, $paidShare);
        });
    }

    private function registerAiPartnerExpense(CommercialOffer $offer, CommercialOfferStatus $status, string $requestType, float $paidShare): void
    {
        $aiItem = $offer->aiItem;
        if (! $aiItem) {
            return;
        }

        $partnerPercent = round(max(0, (float) $aiItem->partner_percent), 2);
        if ($partnerPercent <= 0) {
            return;
        }

        // Партнёр берёт % со всех AI-сумм: текущий месяц + доп. месяцы + баланс ИИ (на пополнение скидка не действует).
        $originalAmount = round(
            ((float) ($aiItem->current_month_amount ?? 0) + (float) $aiItem->total_price) * $paidShare
            + (float) ($aiItem->balance_topup ?? 0),
            4
        );
        if ($originalAmount <= 0) {
            return;
        }

        $partnerAmount = round(max(0, $originalAmount * ($partnerPercent / 100)), 4);
        if ($partnerAmount <= 0) {
            return;
        }

        // partner_expenses.tariff_id is required by existing unique key shape —
        // привязываем к основному тарифу КП, если он есть.
        $resolvedTariffId = $offer->tariff_id ? (int) $offer->tariff_id : null;
        if ($resolvedTariffId === null) {
            return;
        }

        $currencyId = CurrencyResolver::idFromCode((string) $offer->currency);

        $attributes = [
            'partner_id' => (int) $offer->partner_id,
            'client_id' => (int) $offer->organization_id,
            'date' => RegistryDateTimeResolver::resolve($offer, $status),
            'tariff_id' => $resolvedTariffId,
            'partner_amount' => $partnerAmount,
            'original_amount' => $originalAmount,
            'partner_percent' => $partnerPercent,
            'currency_id' => $currencyId,
            'request_type' => $requestType . '_ai',
        ];

        PartnerExpense::query()->updateOrCreate($attributes, $attributes);
    }

    private function resolveDiscountedAmount($item): float
    {
        $itemTotal = (float) $item->total_price;
        return $itemTotal > 0 ? round($itemTotal, 4) : 0.0;
    }

    private function calculateOriginalAmount(float $discountedAmount, float $percent): float
    {
        if ($percent <= 0 || $percent >= 100) {
            return round($discountedAmount, 4);
        }

        $coefficient = 1 - ($percent / 100);
        if ($coefficient <= 0) {
            return round($discountedAmount, 4);
        }

        return round($discountedAmount / $coefficient, 4);
    }

    /**
     * Процент комиссии по строке КП. Ставка партнёра (partner_procents на дату статуса) — потолок:
     * процент из строки КП приходит из браузера и раньше брался как есть (partner_percent=500 давал комиссию x5).
     */
    private function resolvePartnerPercent(CommercialOffer $offer, $item, CommercialOfferStatus $status): float
    {
        $contractPercent = $this->resolveContractPercent($offer, $item, $status);
        $itemPercent = round(max(0, (float) $item->partner_percent), 2);

        if ($itemPercent > 0) {
            return min($itemPercent, $contractPercent);
        }

        return $contractPercent;
    }

    /** Ставка партнёра из partner_procents на дату статуса КП: с подписки или с доп. опций, 0..100. */
    private function resolveContractPercent(CommercialOffer $offer, $item, CommercialOfferStatus $status): float
    {
        $resolvedTariffId = (int) ($item->tariff_id ?: ($offer->tariff_id ?: 0));

        if (!$offer->partner_id) {
            return 0.0;
        }

        // Дата ставки: дата КП, иначе дата статуса оплаты. Без даты процент из КП раньше брался как есть,
        // теперь он ограничен ставкой, поэтому без даты нельзя возвращать 0 — комиссия бы пропала.
        $asOfSource = $offer->status_date ?: ($status->status_date ?: now());
        $asOf = \Illuminate\Support\Carbon::parse($asOfSource)->toDateString();

        $row = PartnerProcent::query()
            ->where('partner_id', (int) $offer->partner_id)
            ->where(function ($query) use ($asOf) {
                $query->whereNull('date')->orWhereDate('date', '<=', $asOf);
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first(['procent_from_tariff', 'procent_from_pack']);

        if (!$row) {
            return 0.0;
        }

        $isTariff = false;
        if ($resolvedTariffId > 0) {
            $tariffRow = Tariff::query()
                ->where('id', $resolvedTariffId)
                ->first(['id', 'is_tariff', 'is_extra_user', 'is_one_time']);

            if ((bool) ($tariffRow?->is_one_time ?? false)) {
                return 0.0;
            }

            $isTariff = (bool) ($tariffRow?->is_tariff) && !(bool) ($tariffRow?->is_extra_user);
        }

        $rawPercent = $isTariff
            ? (float) ($row->procent_from_tariff ?? 0)
            : (float) ($row->procent_from_pack ?? 0);

        $percent = round(max(0, $rawPercent), 2);

        return min(100.0, $percent);
    }

    private function isExternalItem($item): bool
    {
        return (bool) ($item?->tariff?->is_external ?? false);
    }

}
