<?php

namespace App\Services\CommercialOffers;

use App\Models\ClientBalance;
use App\Models\ClientPaymentRegistry;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\ConnectedClientServices;
use App\Models\DiscountExpense;
use App\Models\ImplementationCurrencyRegistry;
use App\Models\OrganizationConnectionStatus;
use App\Models\PartnerExpense;
use App\Services\Ai\AiSubscriptionRegistryService;
use App\Services\ClientBalances\ClientBalanceRegistryService;
use App\Services\ClientPaymentRegistries\ClientPaymentRegistryService;
use App\Services\DiscountExpenses\DiscountExpensesRegistryService;
use App\Services\ImplementationCurrencyRegistries\ImplementationCurrencyRegistryService;
use App\Services\PartnerExpenses\PartnerExpensesRegistryService;
use Illuminate\Support\Carbon;

/** Правка уже проведённой оплаты в админке: сменить дату, способ, счёт или отменить её. */
class PaidOfferCorrectionService
{
    public function __construct(
        private readonly DiscountExpensesRegistryService $discounts,
        private readonly PartnerExpensesRegistryService $partnerExpenses,
        private readonly ClientPaymentRegistryService $payments,
        private readonly ClientBalanceRegistryService $balances,
        private readonly ImplementationCurrencyRegistryService $implementations,
        private readonly AiSubscriptionRegistryService $aiSubscriptions,
    ) {
    }

    /**
     * Оплата осталась оплатой: переписываем только деньги. Услуги, ИИ и CRM не трогаем, иначе правка
     * старой оплаты возвращала старый тариф поверх нового и ещё раз прибавляла пакеты в CRM.
     */
    public function moveTo(CommercialOffer $offer, CommercialOfferStatus $status, Carbon $oldDate, Carbon $newDate): void
    {
        $this->deleteMoney($offer, $oldDate);

        $this->discounts->register($offer, $status);
        $this->partnerExpenses->register($offer, $status);
        $this->payments->register($offer, $status);
        $this->balances->register($offer, $status);
        $this->implementations->register($offer, $status);

        ConnectedClientServices::query()->where('commercial_offer_id', $offer->id)->update(['date' => $newDate, 'account_id' => $status->account_id]);
        $this->replacedServices($offer, $oldDate)->update(['deactivated_at' => $newDate]);
        OrganizationConnectionStatus::query()->where('commercial_offer_id', $offer->id)->update(['status_date' => $newDate]);
    }

    /** Оплату отменили: убираем деньги и услуги и возвращаем то, что она заменила. */
    public function cancel(CommercialOffer $offer, Carbon $oldDate): void
    {
        $this->deleteMoney($offer, $oldDate);
        ImplementationCurrencyRegistry::query()->where('commercial_offer_id', $offer->id)->delete();

        // Если после этого КП уже был следующий, прежние услуги остаются выключенными: действуют услуги нового.
        $wasActive = ConnectedClientServices::query()->where('commercial_offer_id', $offer->id)->where('status', true)->exists();
        ConnectedClientServices::query()->where('commercial_offer_id', $offer->id)->delete();
        if ($wasActive) {
            $this->replacedServices($offer, $oldDate)->update(['status' => true, 'deactivated_at' => null]);
        }

        OrganizationConnectionStatus::query()->where('commercial_offer_id', $offer->id)->delete();
        $this->aiSubscriptions->reverse($offer);
    }

    private function deleteMoney(CommercialOffer $offer, Carbon $date): void
    {
        ClientPaymentRegistry::query()->where('commercial_offer_id', $offer->id)->delete();
        ClientBalance::query()->where('organization_id', $offer->organization_id)->where('type', 'income')->where('date', $date)->delete();
        PartnerExpense::query()->where('client_id', $offer->organization_id)->where('date', $date)->delete();
        DiscountExpense::query()->where('client_id', $offer->organization_id)->where('date', $date)->delete();
    }

    /** Услуги, которые выключила именно эта оплата. */
    private function replacedServices(CommercialOffer $offer, Carbon $date)
    {
        return ConnectedClientServices::query()
            ->where('client_id', $offer->organization_id)
            ->where('commercial_offer_id', '!=', $offer->id)
            ->where('status', false)
            ->where('deactivated_at', $date);
    }
}
