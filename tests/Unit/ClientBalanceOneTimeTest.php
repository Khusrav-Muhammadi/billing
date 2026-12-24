<?php

use App\Models\CommercialOffer;
use App\Models\CommercialOfferItem;
use App\Models\Tariff;
use App\Services\ClientBalances\ClientBalanceRegistryService;

it('разовые и внешние услуги не попадают в приход на баланс', function () {
    $item = function (float $total, float $discount, bool $oneTime = false, bool $external = false) {
        $item = new CommercialOfferItem(['total_price' => $total, 'discount_percent' => $discount]);
        $item->setRelation('tariff', (new Tariff())->forceFill(['is_one_time' => $oneTime, 'is_external' => $external]));

        return $item;
    };
    // КП №326: тариф со скидкой 15 %, SMS, два разовых платежа за ASTERIX.
    $offer = new CommercialOffer();
    $offer->setRelation('items', collect([
        $item(4794, 15), $item(3000, 0), $item(500, 0, oneTime: true), $item(4000, 0, oneTime: true), $item(100, 0, external: true),
    ]));

    $method = new ReflectionMethod(ClientBalanceRegistryService::class, 'calculateGrossAmount');
    $method->setAccessible(true);

    expect($method->invoke(new ClientBalanceRegistryService(), $offer))->toBe(8640.0);
});
