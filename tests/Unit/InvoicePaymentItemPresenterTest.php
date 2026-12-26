<?php

namespace Tests\Unit;

use App\Models\Ai\AiTariffPlan;
use App\Models\Ai\CommercialOfferAiItem;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferItem;
use App\Models\Payment;
use App\Models\PaymentItem;
use App\Models\Tariff;
use App\Services\Payment\InvoicePaymentItemPresenter;
use Tests\TestCase;

class InvoicePaymentItemPresenterTest extends TestCase
{
    public function test_ai_current_month_is_one_and_plan_uses_period_months(): void
    {
        $plan = new AiTariffPlan(['name' => 'AI Chat START', 'category' => 'chat']);
        $aiItem = new CommercialOfferAiItem([
            'period_months' => 11,
            'demo_days' => 0,
            'unit_price' => 152727.2727,
            'total_price' => 1680000,
            'current_month_amount' => 560000,
            'balance_topup' => 0,
        ]);
        $aiItem->setRelation('plan', $plan);

        $offer = new CommercialOffer(['period_months' => 12]);
        $offer->setRelation('items', collect());
        $offer->setRelation('aiItems', collect([$aiItem]));

        $current = new PaymentItem([
            'service_name' => 'ИИ-Агент чатов «AI Chat START (DeepSeek)» — текущий месяц',
            'price' => 560000,
        ]);
        $planLine = new PaymentItem([
            'service_name' => 'ИИ-Агент чатов «AI Chat START (DeepSeek)» (11 мес)',
            'price' => 1680000,
        ]);

        $payment = new Payment();
        $payment->setRelation('paymentItems', collect([$current, $planLine]));

        (new InvoicePaymentItemPresenter())->enrich($payment, $offer);

        $this->assertSame(1, $current->getAttribute('months'));
        $this->assertSame(11, $planLine->getAttribute('months'));
        $this->assertEqualsWithDelta(560000.0, (float) $current->getAttribute('unit_price'), 0.01);
        $this->assertEqualsWithDelta(152727.2727, (float) $planLine->getAttribute('unit_price'), 0.01);
    }

    public function test_ai_does_not_inherit_crm_offer_period(): void
    {
        $offer = new CommercialOffer(['period_months' => 12]);
        $offer->setRelation('items', collect());
        $offer->setRelation('aiItems', collect());

        $item = new PaymentItem([
            'service_name' => 'ИИ-Агент чатов «AI Chat START» — баланс ИИ',
            'price' => 100000,
        ]);
        $payment = new Payment();
        $payment->setRelation('paymentItems', collect([$item]));

        (new InvoicePaymentItemPresenter())->enrich($payment, $offer);

        $this->assertSame(0, $item->getAttribute('months'));
    }

    public function test_crm_line_keeps_offer_item_months(): void
    {
        $tariff = new Tariff(['name' => 'START']);
        $offerItem = new CommercialOfferItem([
            'quantity' => 2,
            'unit_price' => 100,
            'months' => 6,
            'total_price' => 1200,
        ]);
        $offerItem->setRelation('tariff', $tariff);

        $offer = new CommercialOffer(['period_months' => 6]);
        $offer->setRelation('items', collect([$offerItem]));
        $offer->setRelation('aiItems', collect());

        $item = new PaymentItem([
            'service_name' => 'START',
            'price' => 1200,
        ]);
        $payment = new Payment();
        $payment->setRelation('paymentItems', collect([$item]));

        (new InvoicePaymentItemPresenter())->enrich($payment, $offer);

        $this->assertSame(6, $item->getAttribute('months'));
        $this->assertSame(2, $item->getAttribute('quantity'));
        $this->assertEqualsWithDelta(100.0, (float) $item->getAttribute('unit_price'), 0.01);
    }

    public function test_crm_line_price_matches_line_sum_when_offer_unit_price_is_gross(): void
    {
        // Счёт 653: в КП на BASE лишняя скидка 15%, unit_price = 199000 / 0.85.
        $tariff = new Tariff(['name' => 'BASE']);
        $offerItem = new CommercialOfferItem([
            'quantity' => 1,
            'unit_price' => 234117.6471,
            'months' => 12,
            'total_price' => 2388000,
        ]);
        $offerItem->setRelation('tariff', $tariff);

        $offer = new CommercialOffer(['period_months' => 12]);
        $offer->setRelation('items', collect([$offerItem]));
        $offer->setRelation('aiItems', collect());

        $item = new PaymentItem([
            'service_name' => 'Тариф "BASE" (12 мес)',
            'price' => 2388000,
        ]);
        $payment = new Payment();
        $payment->setRelation('paymentItems', collect([$item]));

        (new InvoicePaymentItemPresenter())->enrich($payment, $offer);

        $this->assertSame(12, $item->getAttribute('months'));
        $this->assertEqualsWithDelta(199000.0, (float) $item->getAttribute('unit_price'), 0.01);
    }

    public function test_one_time_implementation_does_not_inherit_offer_period(): void
    {
        $offer = new CommercialOffer(['period_months' => 12]);
        $offer->setRelation('items', collect());
        $offer->setRelation('aiItems', collect());

        $item = new PaymentItem([
            'service_name' => 'Внедрение и обучение',
            'price' => 10950000,
        ]);
        $payment = new Payment(['sum' => 10950000]);
        $payment->setRelation('paymentItems', collect([$item]));

        (new InvoicePaymentItemPresenter())->enrich($payment, $offer);

        $this->assertSame(0, $item->getAttribute('months'));
        $this->assertEqualsWithDelta(10950000.0, (float) $item->getAttribute('unit_price'), 0.01);
    }

    public function test_implementation_invoice_includes_twelve_month_extra_discount(): void
    {
        $offer = new CommercialOffer(['period_months' => 12]);
        // snapshot не в fillable, как и при чтении из базы кладём его напрямую.
        $offer->setAttribute('snapshot', [
            'implementation' => [
                'enabled' => true,
                'price' => 15000000,
                'discount_percent' => 27,
                'discount_percent_base' => 15,
                'discount_percent_12_extra' => 12,
            ],
        ]);
        $offer->setRelation('items', collect());
        $offer->setRelation('aiItems', collect());

        $item = new PaymentItem([
            'service_name' => 'Внедрение и обучение',
            'price' => 12750000,
        ]);
        $payment = new Payment(['sum' => 33495655.65]);
        $payment->setRelation('paymentItems', collect([$item]));

        (new InvoicePaymentItemPresenter())->enrich($payment, $offer);

        $this->assertEqualsWithDelta(10950000.0, (float) $item->price, 0.01);
        $this->assertEqualsWithDelta(31695655.65, (float) $payment->sum, 0.01);
        $this->assertSame(0, $item->getAttribute('months'));
    }

    public function test_partner_invoice_lines_multiply_to_their_sum(): void
    {
        // Партнёр платит в долларах и без своей доли: цена строки берётся из счёта, а не из КП.
        $item = fn (string $name, int $quantity, float $unit, float $total) => tap(
            new CommercialOfferItem(['quantity' => $quantity, 'unit_price' => $unit, 'months' => 6, 'total_price' => $total]),
            fn ($row) => $row->setRelation('tariff', new Tariff(['name' => $name]))
        );
        $offer = new CommercialOffer(['period_months' => 6, 'currency' => 'TJS', 'payable_currency' => 'USD']);
        $offer->setRelation('items', collect([
            $item('STANDART', 1, 470, 2820), $item('Доп. пользователь Standart', 3, 30, 540), $item('Дополнительная воронка', 1, 120, 720),
        ]));
        $offer->setRelation('aiItems', collect());

        $payment = new Payment(['sum' => 441]);
        $payment->setRelation('paymentItems', collect([
            new PaymentItem(['service_name' => 'Тариф "STANDART" (6 мес)', 'price' => 304.8]),
            new PaymentItem(['service_name' => 'Доп. пользователи (×3)', 'price' => 58.32]),
            new PaymentItem(['service_name' => 'Дополнительная воронка (доп. ×1)', 'price' => 77.88]),
            new PaymentItem(['service_name' => 'Внедрение: ИИ-Агент чатов «Chat Start»', 'price' => 2820]),
        ]));

        $rows = (new InvoicePaymentItemPresenter())->enrich($payment, $offer)
            ->map(fn ($row) => [$row->getAttribute('quantity'), $row->getAttribute('months'), round((float) $row->getAttribute('unit_price'), 2)])
            ->all();

        $this->assertSame([[1, 6, 50.8], [3, 6, 3.24], [1, 6, 12.98], [1, 0, 2820.0]], $rows);
    }
}
