<?php

namespace App\Listeners;

use App\Events\CommercialOfferAiTopUpPaidStatusEvent;
use App\Services\Ai\AiBalanceTopUpService;

class CommercialOfferAiTopUpPaidStatusListener
{
    public function __construct(
        private readonly AiBalanceTopUpService $topUp,
    ) {
    }

    public function handle(CommercialOfferAiTopUpPaidStatusEvent $event): void
    {
        $this->topUp->topUpFromOffer($event->offer);
    }
}
