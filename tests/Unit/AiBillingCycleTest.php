<?php

use App\Models\Ai\AiBalance;
use App\Models\Ai\AiBalanceTransaction;
use App\Models\Ai\AiSubscription;
use App\Services\Ai\AiBalanceTopUpService;
use App\Services\Ai\AiSubscriptionRegistryService;
use App\Services\Ai\CallAnalyseQuotaResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AccountingSchema as A;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/* ИИ-счёт: покупка месяца 1-го числа, продление заранее, пополнение. */
uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 12:00:00');
    A::up();
    Http::preventStrayRequests();
});

afterEach(fn () => Carbon::setTestNow());

function crmAnswers(int $status = 200): void
{
    Http::fake(['*.crm.test/*' => Http::response(['result' => ['ok' => true]], $status)]);
}

function wallet(float $ai, float $limited = 0, bool $on = true): void
{
    DB::table('ai_balances')->insert(['organization_id' => V::TJ_ORG, 'currency_id' => 3, 'limited_balance' => $limited, 'ai_balance' => $ai, 'is_agent_enabled' => $on]);
}

function subscribe(int $plan, string $expires, int $offerId, array $extra = []): AiSubscription
{
    return AiSubscription::query()->create($extra + ['organization_id' => V::TJ_ORG, 'plan_id' => $plan, 'status' => true, 'period_months' => 3, 'price_paid' => 1,
        'started_at' => '2026-12-01', 'expires_at' => $expires . ' 23:59:59', 'commercial_offer_id' => $offerId]);
}

function renewAi(int $plan, float $unit, float $currentMonth = 0): array
{
    $offer = A::offer(['request_type' => 'renewal'], []);
    DB::table('commercial_offer_ai_items')->insert(['commercial_offer_id' => $offer->id, 'plan_id' => $plan, 'period_months' => 3, 'unit_price' => $unit, 'original_price' => $unit * 3, 'total_price' => $unit * 3, 'current_month_amount' => $currentMonth]);
    app(AiSubscriptionRegistryService::class)->register($offer, A::paid($offer));

    return [$offer, AiSubscription::query()->where('commercial_offer_id', $offer->id)->first()];
}

it('1-го числа покупает лимит чата и анализа звонков и включает агента, второй запуск ничего не покупает', function () {
    crmAnswers();
    wallet((590 + 350) * 2, 0, false);
    subscribe(A::CHAT_PLAN, '2027-02-28', 1);
    subscribe(A::CALL_PLAN, '2027-02-28', 2);
    expect(AiBalance::query()->first()->reservedWalletAmount())->toBe(1880.0);

    Carbon::setTestNow('2027-01-01 00:01:00');
    $this->artisan('app:ai-start-of-month')->assertSuccessful();
    $this->artisan('app:ai-start-of-month')->assertSuccessful();

    $balance = AiBalance::query()->first();
    expect((float) $balance->limited_balance)->toBe(940.0)
        ->and((float) $balance->ai_balance)->toBe(940.0)
        ->and((bool) $balance->is_agent_enabled)->toBeTrue()
        ->and($balance->reservedWalletAmount())->toBe(940.0);
});

it('выключает агента, если на месяц не хватает денег, и не трогает кошелёк, если CRM не ответила', function () {
    crmAnswers(530);
    wallet(100, 0, true);
    subscribe(A::CHAT_PLAN, '2027-02-28', 1);
    Carbon::setTestNow('2027-01-01 00:01:00');
    $this->artisan('app:ai-start-of-month')->assertSuccessful();

    $balance = AiBalance::query()->first();
    expect((bool) $balance->is_agent_enabled)->toBeFalse()->and((float) $balance->ai_balance)->toBe(100.0);
});

it('продление заранее оставляет старую подписку до её срока и даёт ровно оплаченные месяцы', function () {
    crmAnswers();
    wallet(590, 50);
    $old = subscribe(A::CHAT_PLAN, '2027-01-31', 9001);
    [$offer, $new] = renewAi(A::CHAT_PLAN, 590, 114.19);

    expect([$new->started_at->toDateString(), $new->expires_at->toDateString(), (int) $new->period_months])->toBe(['2027-02-01', '2027-04-30', 3])
        ->and((bool) $old->fresh()->status)->toBeTrue();

    Carbon::setTestNow('2027-01-01 00:01:00');
    $this->artisan('app:ai-start-of-month');
    expect(AiBalanceTransaction::query()->where('type', 'tariff_grant')->count())->toBe(1);

    app(AiSubscriptionRegistryService::class)->reverse($offer);
    expect(AiSubscription::query()->where('status', true)->pluck('id')->all())->toBe([$old->id]);
});

it('продление анализа звонков заранее не обнуляет минуты', function () {
    crmAnswers();
    wallet(350, 50);
    subscribe(A::CALL_PLAN, '2027-01-31', 9001);
    renewAi(A::CALL_PLAN, 350);

    expect(app(CallAnalyseQuotaResolver::class)->forOrganization(V::TJ_ORG)['daily_minutes'])->toBe(30);
});

it('зачисляет пополнение, даже если счёта ИИ ещё не было или CRM не ответила', function () {
    config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs']);
    crmAnswers(530);
    app(AiBalanceTopUpService::class)->topUpFromOffer(A::offer(['request_type' => 'ai_topup', 'grand_total' => 500], []));

    expect((float) AiBalance::query()->first()->ai_balance)->toBe(500.0)->and((int) AiBalance::query()->first()->currency_id)->toBe(3)
        ->and(DB::table('jobs')->count())->toBe(1);
});
