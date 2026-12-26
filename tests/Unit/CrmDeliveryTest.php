<?php

use App\Jobs\ActivationJob;
use App\Jobs\TariffExtensionJob;
use App\Models\CommercialOffer;
use App\Models\Organization;
use App\Services\CommercialOffers\CommercialOfferProvisioningService;
use App\Services\ConnectedClientServices\ConnectedClientServicesExtraServiceRegistryService;
use App\Services\ConnectedClientServices\ConnectedClientServicesRegistryService;
use App\Services\Storage\StorageQuotaSyncService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AccountingSchema as A;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/* Что оплачено, то и доступно в CRM. CRM подменена копией её правил: update-tariff ставит, add-pack прибавляет. */
uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 12:00:00');
    A::up();
    $this->mock(StorageQuotaSyncService::class)->shouldReceive('syncOrganization')->andReturnNull();
    $this->crm = new class {
        public array $org = ['user_count' => 30, 'channels_count' => 3, 'sales_funnel_count' => 0, 'has_access' => true];
        public array $packs = [];
        public array $calls = [];
        public bool $takesFunnels = true;
        /** @var list<string> пути и типы, на которых CRM отвечает ошибкой */
        public array $broken = [];

        public function __invoke(HttpRequest $request)
        {
            $data = $request->data();
            $path = str_replace('/api/organization/', '', (string) parse_url($request->url(), PHP_URL_PATH));
            $this->calls[] = $call = $path . (isset($data['type']) ? ':' . $data['type'] : '');
            if (in_array($call, $this->broken, true)) {
                return Http::response('error code: 530', 530);
            }
            if ($path === 'update-tariff') {
                $fields = ['user_count', 'channels_count', ...($this->takesFunnels ? ['sales_funnel_count'] : [])];
                $this->org = array_merge($this->org, array_intersect_key($data, array_flip($fields)));

                return Http::response($this->takesFunnels ? ['result' => array_intersect_key($this->org, array_flip($fields))] : '');
            }
            if (in_array($path, ['activation', 'tariff-extension'], true)) {
                $this->org['has_access'] = $data['has_access'];
            }
            if ($path === 'add-pack') {
                $field = ['add_user' => 'user_count', 'add_sales_funnel' => 'sales_funnel_count', 'add_insta_channel' => 'channels_count'][$data['type']] ?? null;
                $field ? $this->org[$field] += $data['amount'] : $this->packs[] = $data['type'];
            }

            return Http::response(['result' => []]);
        }
    };
    Http::preventStrayRequests();
    Http::fake(['*.crm.test/*' => fn (HttpRequest $r) => ($this->crm)($r)]);
});

afterEach(fn () => Carbon::setTestNow());

function deliver(string $type, array $items, ?string $at = null): CommercialOffer
{
    if ($at) {
        Carbon::setTestNow($at);
    }
    $offer = A::offer(['request_type' => $type], $items);
    $status = A::paid($offer);
    $service = app(CommercialOfferProvisioningService::class);
    if ($type === 'connection_extra_services') {
        app(ConnectedClientServicesExtraServiceRegistryService::class)->register($offer, $status);
        $service->provisionConnectionExtraServices($offer->fresh());

        return $offer;
    }
    app(ConnectedClientServicesRegistryService::class)->register($offer, $status);
    DB::table('organization_connection_statuses')->insert(['organization_id' => V::TJ_ORG, 'status' => 'connected', 'commercial_offer_id' => $offer->id, 'status_date' => now()]);
    $type === 'renewal' ? $service->provisionRenewal($offer->fresh()) : $service->provisionConnection($offer->fresh());

    return $offer;
}

it('открывает включённые и купленные воронки, пользователей и каналы', function (bool $newCrm) {
    $this->crm->takesFunnels = $newCrm;
    deliver('connection', [V::STANDART => 1, A::FUNNEL => 1, A::EXTRA_USER => 4, A::CHANNEL => 2]);

    // Как в КП 498: STANDART и одна доп. воронка — в CRM должно быть две.
    expect($this->crm->org)->toMatchArray(['sales_funnel_count' => 2, 'user_count' => 14, 'channels_count' => 5]);
})->with(['новая CRM' => true, 'CRM до обновления' => false]);

it('оставляет купленное при продлении и добавляет новое', function (bool $newCrm) {
    $this->crm->takesFunnels = $newCrm;
    deliver('connection', [V::STANDART => 1, A::FUNNEL => 1, A::EXTRA_USER => 5], '2026-06-26 12:00:00');
    deliver('connection_extra_services', [A::EXTRA_USER => 2], '2026-08-01 12:00:00');
    expect($this->crm->org)->toMatchArray(['sales_funnel_count' => 2, 'user_count' => 17]);

    deliver('renewal', [V::STANDART => 1, A::FUNNEL => 1, A::EXTRA_USER => 7], '2026-12-26 12:00:00');
    expect($this->crm->org)->toMatchArray(['sales_funnel_count' => 2, 'user_count' => 17]);

    deliver('renewal', [V::STANDART => 1, A::FUNNEL => 3, A::EXTRA_USER => 8], '2026-12-27 12:00:00');
    expect($this->crm->org)->toMatchArray(['sales_funnel_count' => 4, 'user_count' => 18]);
})->with(['новая CRM' => true, 'CRM до обновления' => false]);

it('не снижает лимит, поднятый в CRM вручную, при покупке доп. услуг', function () {
    deliver('connection', [V::STANDART => 1], '2026-06-26 12:00:00');
    $this->crm->org['user_count'] = 20;
    deliver('connection_extra_services', [A::EXTRA_USER => 1]);

    expect($this->crm->org['user_count'])->toBe(21);
});

it('не роняет выдачу из-за услуги, которой нет в CRM', function () {
    deliver('connection', [V::STANDART => 1, A::TRAINING => 1, A::WAREHOUSE => 1]);

    expect($this->crm->packs)->toBe(['good_accounting']);
});

it('повторяет только то, на чём CRM ответила ошибкой', function () {
    config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs']);
    $this->crm->broken = ['update-tariff', 'add-pack:good_accounting'];
    deliver('connection', [V::STANDART => 1, A::FUNNEL => 1, A::WAREHOUSE => 1]);
    expect($this->crm->org['sales_funnel_count'])->toBe(0)->and(DB::table('jobs')->count())->toBe(2);

    $this->crm->broken = [];
    Carbon::setTestNow(now()->addMinutes(2));
    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true])->run();

    expect($this->crm->org)->toMatchArray(['sales_funnel_count' => 2, 'user_count' => 10])
        ->and($this->crm->packs)->toBe(['good_accounting'])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('отключает и включает клиента одинаково в биллинге и в CRM', function () {
    $state = fn (): array => [(bool) Organization::query()->find(V::TJ_ORG)->has_access, (bool) DB::table('clients')->where('id', 10)->value('is_active'), $this->crm->org['has_access']];

    ActivationJob::dispatchSync([V::TJ_ORG], 'tj', false, true, 1, 'insufficient_balance');
    expect($state())->toBe([false, false, false]);
    ActivationJob::dispatchSync([V::TJ_ORG], 'tj', true, true, 1);
    expect($state())->toBe([true, true, true]);
});

it('не открывает доступ повтором, если клиента успели отключить', function () {
    DB::table('organizations')->where('id', V::TJ_ORG)->update(['has_access' => false]);
    TariffExtensionJob::dispatchSync(Organization::query()->find(V::TJ_ORG));

    expect($this->crm->calls)->toBe([]);
});
