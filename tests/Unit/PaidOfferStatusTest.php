<?php

use App\Jobs\ActivationJob;
use App\Models\ConnectedClientServices;
use App\Services\CommercialOffers\CommercialOfferPaymentNotificationService;
use App\Services\DayClosings\DayClosingService;
use App\Services\Referrals\ReferralService;
use App\Services\Storage\StorageQuotaSyncService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccountingSchema as A;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/* Деньги после оплаты: отметка в админке, правка, отмена, закрытие дня. */
uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 12:00:00');
    A::up();
    A::asAdmin($this);
    $this->mock(StorageQuotaSyncService::class)->shouldReceive('syncOrganization')->andReturnNull();
    $this->mock(CommercialOfferPaymentNotificationService::class)->shouldReceive('send')->andReturnNull();
    $this->mock(ReferralService::class)->shouldReceive('handleOfferPaid')->andReturnNull();
    Http::fake(['*.crm.test/*' => Http::response(['result' => ['sales_funnel_count' => 1]])]);
});

afterEach(fn () => Carbon::setTestNow());

function mark(TestCase $test, int $offerId, string $status, string $date, string $method = 'cash')
{
    return $test->post("/application/{$offerId}/statuses", ['status' => $status, 'status_date' => $date, 'payment_method' => $method]);
}

function correct(TestCase $test, int $offerId, string $status, string $date, string $method = 'cash')
{
    $id = DB::table('commercial_offer_statuses')->where('commercial_offer_id', $offerId)->where('status', 'paid')->value('id');

    return $test->post("/application/status/{$id}/edit", ['status' => $status, 'status_date' => $date, 'payment_method' => $method]);
}

function activeServices(): array
{
    return ConnectedClientServices::query()->where('client_id', V::TJ_ORG)->where('status', true)->orderBy('id')->get()
        ->mapWithKeys(fn ($row): array => [$row->tariff_id => (float) $row->service_total_amount])->all();
}

it('проводит оплату один раз, сколько бы раз её ни отметили', function () {
    $offer = A::offer([], [V::STANDART => [1, 2820]]);
    mark($this, $offer->id, 'paid', '2026-12-26')->assertSessionHasNoErrors();
    mark($this, $offer->id, 'paid', '2026-12-26')->assertSessionHasErrors('status');
    mark($this, $offer->id, 'canceled', '2026-12-26')->assertSessionHasErrors('status');

    expect((float) DB::table('client_balances')->sum('sum'))->toBe(2820.0)
        ->and(DB::table('client_payment_registries')->count())->toBe(1)
        ->and($offer->fresh()->status)->toBe('paid')
        ->and($offer->fresh()->status_date->toDateString())->toBe('2026-12-26');
});

it('не делает демо-клиента платным без оплаты', function () {
    DB::table('clients')->where('id', 10)->update(['is_demo' => 1, 'is_active' => 0]);
    mark($this, A::offer()->id, 'pending', '2026-12-26');
    expect((bool) DB::table('clients')->where('id', 10)->value('is_demo'))->toBeTrue();

    mark($this, A::offer()->id, 'paid', '2026-12-26');
    expect((array) DB::table('clients')->where('id', 10)->first(['is_demo', 'is_active']))->toEqual(['is_demo' => 0, 'is_active' => 1]);
});

it('правка старой оплаты меняет дату и деньги, но не возвращает старый тариф', function () {
    Carbon::setTestNow('2026-06-01 10:00:00');
    $old = A::offer(['tariff_id' => V::BASE, 'grand_total' => 1080], [V::BASE => [1, 1080]]);
    mark($this, $old->id, 'paid', '2026-06-01');
    Carbon::setTestNow('2026-11-20 10:00:00');
    mark($this, A::offer(['request_type' => 'renewal'], [V::STANDART => [1, 2820]])->id, 'paid', '2026-11-20');
    expect(activeServices())->toBe([V::STANDART => 470.0]);

    Carbon::setTestNow('2026-12-26 12:00:00');
    $sent = Http::recorded()->count();
    correct($this, $old->id, 'paid', '2026-06-03', 'cash')->assertSessionHasNoErrors();

    expect(activeServices())->toBe([V::STANDART => 470.0])
        ->and(Http::recorded()->count())->toBe($sent)
        ->and((float) DB::table('client_balances')->sum('sum'))->toBe(3900.0)
        ->and(DB::table('client_balances')->where('date', 'like', '2026-06-03%')->count())->toBe(1)
        ->and(DB::table('client_payment_registries')->where('commercial_offer_id', $old->id)->value('payment_method'))->toBe('cash');
});

it('отмена продления возвращает прежние услуги', function () {
    Carbon::setTestNow('2026-06-01 10:00:00');
    mark($this, A::offer(['tariff_id' => V::BASE, 'grand_total' => 1080], [V::BASE => [1, 1080], A::WAREHOUSE => [1, 600]])->id, 'paid', '2026-06-01');
    Carbon::setTestNow('2026-12-26 12:00:00');
    $renewal = A::offer(['request_type' => 'renewal'], [V::STANDART => [1, 2820]]);
    mark($this, $renewal->id, 'paid', '2026-12-26');
    correct($this, $renewal->id, 'canceled', '2026-12-26')->assertSessionHasNoErrors();

    expect(activeServices())->toBe([V::BASE => 180.0, A::WAREHOUSE => 100.0])
        ->and((float) DB::table('client_balances')->sum('sum'))->toBe(1680.0);
});

it('в день продления списывает только новый тариф и не отключает клиента, оплатившего перед закрытием', function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    mark($this, A::offer(['tariff_id' => V::BASE, 'grand_total' => 1080], [V::BASE => [1, 1080]])->id, 'paid', '2026-12-01');
    DB::table('client_balances')->delete();
    Carbon::setTestNow('2026-12-26 23:40:00');
    mark($this, A::offer(['request_type' => 'renewal'], [V::STANDART => [1, 2820]])->id, 'paid', '2026-12-26');
    Queue::fake();
    Carbon::setTestNow('2026-12-26 23:50:00');
    app(DayClosingService::class)->createDocumentsForPeriod(now(), now(), 1);

    expect((float) DB::table('day_closing_client_details')->sum('monthly_sum'))->toBe(470.0);
    Queue::assertNotPushed(ActivationJob::class);
});

it('пересоздание старого закрытия не отключает того, кто с тех пор оплатил', function () {
    Carbon::setTestNow('2026-11-01 10:00:00');
    mark($this, A::offer(['tariff_id' => V::BASE, 'grand_total' => 1080], [V::BASE => [1, 1080]])->id, 'paid', '2026-11-01');
    DB::table('client_balances')->delete();
    Carbon::setTestNow('2026-12-26 12:00:00');
    mark($this, A::offer(['request_type' => 'renewal'], [V::STANDART => [1, 2820]])->id, 'paid', '2026-12-26');
    Queue::fake();
    app(DayClosingService::class)->createDocumentsForPeriod(Carbon::parse('2026-12-10'), Carbon::parse('2026-12-10'), 1);

    Queue::assertNotPushed(ActivationJob::class);
    expect((bool) DB::table('organizations')->where('id', V::TJ_ORG)->value('has_access'))->toBeTrue();
});
