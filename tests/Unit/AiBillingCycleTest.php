<?php

use App\Models\Ai\AiBalance;
use App\Models\Ai\AiBalanceTransaction;
use App\Models\Ai\AiSubscription;
use App\Models\Ai\AiUsageRawLog;
use App\Services\Ai\AiBalanceTopUpService;
use App\Services\Ai\AiBillingService;
use App\Services\Ai\AiCrmFetchService;
use App\Services\Ai\AiSubscriptionRegistryService;
use App\Services\Ai\CallAnalyseQuotaResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AccountingSchema as A;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/* ИИ-счёт: покупка месяца 1-го числа, загрузка расхода из CRM, продление заранее, пополнение. */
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

it('модель без цены не останавливает списание, а её расход списывается, когда цену добавят', function () {
    wallet(0, 100);
    $subscription = subscribe(A::CHAT_PLAN, '2026-12-31', 1, ['last_crm_fetch_at' => '2026-12-26 11:30:00']);
    $log = fn (int $id, string $model): array => ['id' => $id, 'model_key' => $model, 'prompt_tokens' => 1000000, 'prompt_cache_hit_tokens' => 0, 'completion_tokens' => 0, 'created_at' => '2026-12-26 11:45:00'];
    $pages = Http::sequence()->push(['result' => [$log(1, 'deepseek-flash'), $log(2, 'claude-haiku-5-5'), $log(3, 'deepseek-flash')]])->push(['result' => []]);
    Http::fake(['*.crm.test/api/ai/token-logs*' => $pages]);

    app(AiCrmFetchService::class)->fetchAll();
    app(AiBillingService::class)->processOrganization(V::TJ_ORG);
    expect((float) AiBalance::query()->first()->limited_balance)->toBe(80.0)
        ->and(AiUsageRawLog::query()->where('processed', false)->pluck('crm_log_id')->all())->toBe([2])
        ->and($subscription->fresh()->last_crm_fetch_at->toDateTimeString())->toBe('2026-12-26 12:00:00');

    DB::table('ai_models')->insert(['id' => 2, 'name' => 'claude-haiku-5-5', 'is_active' => true]);
    A::modelPrice(2);
    app()->forgetInstance(AiCrmFetchService::class);
    app(AiCrmFetchService::class)->fetchAll();
    app(AiBillingService::class)->processOrganization(V::TJ_ORG);
    expect((float) AiBalance::query()->first()->limited_balance)->toBe(70.0)->and(AiUsageRawLog::query()->where('processed', false)->count())->toBe(0);
});

it('загружает накопившийся расход целиком, сколько бы страниц ни было', function () {
    wallet(100000);
    subscribe(A::CHAT_PLAN, '2027-04-30', 1, ['last_crm_fetch_at' => '2026-12-07 15:30:00']);
    Http::fake(['*.crm.test/api/ai/token-logs*' => function (HttpRequest $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $page = intdiv((int) ($q['after_id'] ?? 0), 1000) + 1;
        $rows = array_fill(0, 999, ['id' => 0]);
        $rows[] = ['id' => $page * 1000, 'model_key' => 'deepseek-flash', 'prompt_tokens' => 1000, 'created_at' => '2026-12-08 10:00:00'];

        return Http::response(['result' => $page > 53 ? [] : $rows]);
    }]);
    app(AiCrmFetchService::class)->fetchAll();

    expect(AiUsageRawLog::query()->count())->toBe(53)
        ->and(DB::table('integration_action_logs')->whereNotNull('response')->count())->toBe(0);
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
