<?php

use App\Models\Ai\CommercialOfferAiItem;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Services\ClientPaymentRegistries\ClientPaymentRegistryService;
use App\Services\Dashboard\DashboardMetricsService;
use App\Services\PartnerExpenses\PartnerExpensesRegistryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

// Комиссия партнёра с ИИ и суммы дашборда по курсу дня.

beforeEach(function () {
    config(['database.connections.commission' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'commission']);
    DB::purge('commission');
    Schema::create('currencies', function (Blueprint $t) {
        $t->id();
        $t->string('symbol_code');
    });
    DB::table('currencies')->insert([['id' => 1, 'symbol_code' => 'USD'], ['id' => 3, 'symbol_code' => 'TJS']]);
    Schema::create('currency_rates', function (Blueprint $t) {
        $t->id();
        $t->integer('base_currency_id');
        $t->integer('quote_currency_id');
        $t->decimal('rate', 20, 6);
        $t->date('rate_date');
    });
    Schema::create('client_payment_registries', function (Blueprint $t) {
        $t->id();
        foreach (['organization_id', 'commercial_offer_id', 'partner_id', 'account_id', 'tariff_currency_id', 'payment_currency_id'] as $c) {
            $t->integer($c)->nullable();
        }
        foreach (['gross_amount', 'net_amount', 'tariff_amount', 'payment_amount'] as $c) {
            $t->decimal($c, 20, 4)->nullable();
        }
        $t->string('payment_method')->nullable();
        $t->string('request_type')->nullable();
        $t->dateTime('date')->nullable();
        $t->timestamps();
    });
    Schema::create('partner_expenses', function (Blueprint $t) {
        $t->id();
        foreach (['partner_id', 'client_id', 'tariff_id', 'currency_id'] as $c) {
            $t->integer($c)->nullable();
        }
        foreach (['partner_amount', 'original_amount', 'partner_percent'] as $c) {
            $t->decimal($c, 20, 4)->nullable();
        }
        $t->string('request_type')->nullable();
        $t->dateTime('date')->nullable();
        $t->timestamps();
    });
});

it('комиссия партнёра считается с каждого ИИ-агента и вычитается из чистого дохода', function () {
    $offer = new CommercialOffer(['organization_id' => 5, 'partner_id' => 30, 'tariff_id' => 2, 'currency' => 'TJS', 'payable_currency' => 'TJS', 'request_type' => 'connection', 'grand_total' => 3000, 'payable_total' => 2100, 'status_date' => '2026-12-20']);
    $offer->id = 9;
    $ai = fn (float $month, float $total, float $topup) => new CommercialOfferAiItem(['partner_percent' => 30, 'current_month_amount' => $month, 'total_price' => $total, 'balance_topup' => $topup]);
    $offer->setRelation('items', collect());
    $offer->setRelation('aiItems', collect([$ai(100, 900, 0), $ai(200, 1700, 100)]));
    $status = new CommercialOfferStatus(['status' => 'paid', 'status_date' => '2026-12-20', 'payment_method' => 'invoice']);

    app(PartnerExpensesRegistryService::class)->register($offer, $status);
    app(ClientPaymentRegistryService::class)->register($offer, $status);

    expect(DB::table('partner_expenses')->get(['original_amount', 'partner_amount', 'request_type'])->map(fn ($r) => [(float) $r->original_amount, (float) $r->partner_amount, $r->request_type])->all())
        ->toBe([[3000.0, 900.0, 'connection_ai']])
        ->and((float) DB::table('client_payment_registries')->value('net_amount'))->toBe(2100.0);
});

it('дашборд переводит сумму по курсу её дня, новый курс прошлые месяцы не меняет', function () {
    $rate = fn (float $value, string $date) => DB::table('currency_rates')->insert(['base_currency_id' => 1, 'quote_currency_id' => 3, 'rate' => $value, 'rate_date' => $date]);
    $rate(10, '2026-03-01');
    $rate(8, '2026-06-01');
    $toUsd = function (string $date): float {
        $service = app(DashboardMetricsService::class);
        $context = (new ReflectionMethod($service, 'buildCurrencyContext'))->invoke($service, 2026);

        return (new ReflectionMethod($service, 'toUsd'))->invokeArgs($service, [800.0, 3, &$context, $date]);
    };

    // До первого курса берём самый старый из известных.
    expect([$toUsd('2026-01-10 09:00:00'), $toUsd('2026-05-31 23:00:00'), $toUsd('2026-06-01 00:00:00')])->toBe([80.0, 80.0, 100.0]);
    $rate(4, '2026-12-26');
    expect([$toUsd('2026-06-02'), $toUsd('2026-12-26')])->toBe([100.0, 200.0]);
});

it('курс с опечаткой не сохраняется', function () {
    DB::table('currency_rates')->insert(['base_currency_id' => 1, 'quote_currency_id' => 3, 'rate' => 9.2518, 'rate_date' => '2026-12-26']);
    $passes = fn ($rate, int $quote = 3) => validator(['rate' => $rate], ['rate' => [new App\Rules\PlausibleRate(1, $quote)]])->passes();

    expect([$passes(9.5), $passes(92.518), $passes(0.92518), $passes(12000, 2)])->toBe([true, false, false, true]);
});
