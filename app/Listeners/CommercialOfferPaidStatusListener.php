<?php

namespace App\Listeners;

use App\Events\CommercialOfferPaidStatusEvent;
use App\Services\Ai\AiBalanceTopUpService;
use App\Services\ClientBalances\ClientBalanceRegistryService;
use App\Services\ClientPaymentRegistries\ClientPaymentRegistryService;
use App\Services\CommercialOffers\CommercialOfferPaymentNotificationService;
use App\Services\CommercialOffers\CommercialOfferProvisioningService;
use App\Services\ConnectedClientServices\ConnectedClientServicesRegistryService;
use App\Services\DiscountExpenses\DiscountExpensesRegistryService;
use App\Services\ImplementationCurrencyRegistries\ImplementationCurrencyRegistryService;
use App\Services\OrganizationConnectionStatuses\OrganizationConnectionStatusRegistryService;
use App\Services\Ai\AiSubscriptionRegistryService;
use App\Services\PartnerExpenses\PartnerExpensesRegistryService;
use App\Services\Referrals\ReferralService;

class CommercialOfferPaidStatusListener
{
    public function __construct(
        private ConnectedClientServicesRegistryService $connectedClientServicesRegistryService,
        private DiscountExpensesRegistryService $discountExpensesRegistryService,
        private PartnerExpensesRegistryService $partnerExpensesRegistryService,
        private ClientPaymentRegistryService $clientPaymentRegistryService,
        private ClientBalanceRegistryService $clientBalanceRegistryService,
        private ImplementationCurrencyRegistryService $implementationCurrencyRegistryService,
        private OrganizationConnectionStatusRegistryService $organizationConnectionStatusRegistryService,
        private CommercialOfferProvisioningService $commercialOfferProvisioningService,
        private CommercialOfferPaymentNotificationService $paymentNotificationService,
        private AiSubscriptionRegistryService $aiSubscriptionRegistryService,
        private AiBalanceTopUpService $aiBalanceTopUpService,
        private ReferralService $referralService
    ) {
    }

    public function handle(CommercialOfferPaidStatusEvent $event): void
    {
        $offer = $event->offer;

        if (trim((string) ($offer->request_type ?: '')) === 'ai_topup') {
            $this->aiBalanceTopUpService->topUpFromOffer($offer);

            return;
        }

        $this->connectedClientServicesRegistryService->register($offer, $event->status);
        $this->discountExpensesRegistryService->register($offer, $event->status);
        $this->partnerExpensesRegistryService->register($offer, $event->status);
        $this->clientPaymentRegistryService->register($offer, $event->status);
        $this->clientBalanceRegistryService->register($offer, $event->status);
        $this->implementationCurrencyRegistryService->register($offer, $event->status);
        $this->organizationConnectionStatusRegistryService->registerConnected($offer, $event->status);
        $this->commercialOfferProvisioningService->provisionConnection($offer);
        $this->paymentNotificationService->send($offer, $event->status);
        $this->aiSubscriptionRegistryService->register($offer, $event->status);
        // Бонус пригласившему, если это первая оплата приглашённого друга. Ошибки глушит сам сервис.
        $this->referralService->handleOfferPaid($offer, $event->status);
    }
}
