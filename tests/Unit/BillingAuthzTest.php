<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * T0.8: роли и владелец на маршрутах под auth:sanctum.
 * Изолированная sqlite :memory: со своими таблицами, без миграций: RefreshDatabase здесь не нужен.
 */

uses(TestCase::class);

beforeEach(function () {
    config()->set('database.default', 'sqlite');
    config()->set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');

    // Наблюдатели моделей пишут историю, джобы ходят в CRM: здесь проверяем только доступ.
    Event::fake();
    Queue::fake();

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->nullable();
        $table->string('password')->nullable();
        $table->string('role')->nullable();
        $table->string('approval_status')->nullable();
        $table->unsignedBigInteger('country_id')->nullable();
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->timestamps();
    });
    Schema::create('clients', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('phone')->nullable();
        $table->string('email')->nullable();
        $table->string('sub_domain')->nullable();
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->unsignedBigInteger('manager_id')->nullable();
        $table->unsignedBigInteger('country_id')->nullable();
        $table->unsignedBigInteger('tariff_id')->nullable();
        $table->unsignedBigInteger('sale_id')->nullable();
        $table->boolean('is_demo')->default(false);
        $table->boolean('nfr')->default(false);
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });
    Schema::create('organizations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('client_id');
        $table->string('name');
        $table->string('phone')->nullable();
        $table->string('email')->nullable();
        $table->string('INN')->nullable();
        $table->string('legal_name')->nullable();
        $table->string('order_number')->nullable();
        $table->decimal('balance', 20, 4)->default(0);
        $table->boolean('has_access')->default(true);
        $table->timestamps();
    });
    Schema::create('organization_packs', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id');
        $table->unsignedBigInteger('pack_id')->nullable();
        $table->date('date')->nullable();
        $table->integer('amount')->nullable();
        $table->timestamps();
    });
    Schema::create('transactions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('client_id');
        $table->unsignedBigInteger('organization_id')->nullable();
        $table->unsignedBigInteger('tariff_id')->nullable();
        $table->unsignedBigInteger('sale_id')->nullable();
        $table->decimal('sum', 20, 4);
        $table->decimal('accounted_amount', 20, 4)->nullable();
        $table->string('type')->nullable();
        $table->string('source_type')->nullable();
        $table->boolean('approved')->nullable();
        $table->string('purpose')->nullable();
        $table->string('provider')->nullable();
        $table->timestamps();
    });
    Schema::create('payments', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->string('phone')->nullable();
        $table->string('email')->nullable();
        $table->decimal('sum', 20, 4)->default(0);
        $table->string('payment_type')->nullable();
        $table->timestamps();
    });
    Schema::create('commercial_offers', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('organization_id')->nullable();
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->unsignedBigInteger('created_by')->nullable();
        $table->unsignedBigInteger('payment_id')->nullable();
        $table->string('status')->nullable();
        $table->timestamps();
    });

    $user = function (string $role, array $extra = []): User {
        $id = DB::table('users')->insertGetId($extra + [
            'name' => $role,
            'email' => $role . uniqid() . '@example.test',
            'role' => $role,
            'country_id' => 1,
        ]);

        return User::query()->findOrFail($id);
    };

    $this->admin = $user('admin');
    $this->partner = $user('partner', ['approval_status' => 'approved']);
    $this->otherPartner = $user('partner', ['approval_status' => 'approved']);
    $this->manager = $user('manager', ['partner_id' => $this->partner->id]);
    $this->pendingPartner = $user('partner', ['approval_status' => 'pending']);

    $this->ownClientId = DB::table('clients')->insertGetId([
        'name' => 'Свой', 'sub_domain' => 'own', 'partner_id' => $this->partner->id, 'country_id' => 1,
    ]);
    $this->foreignClientId = DB::table('clients')->insertGetId([
        'name' => 'Чужой', 'sub_domain' => 'foreign', 'partner_id' => $this->otherPartner->id, 'country_id' => 1,
    ]);
    $this->ownOrgId = DB::table('organizations')->insertGetId([
        'client_id' => $this->ownClientId, 'name' => 'Своя орг', 'balance' => 100,
    ]);
    $this->foreignOrgId = DB::table('organizations')->insertGetId([
        'client_id' => $this->foreignClientId, 'name' => 'Чужая орг', 'balance' => 100, 'INN' => '111',
    ]);
    $this->ownPackId = DB::table('organization_packs')->insertGetId([
        'organization_id' => $this->ownOrgId, 'pack_id' => 1, 'amount' => 1,
    ]);
});

function sanctumRoute(string $method, string $uri): ?\Illuminate\Routing\Route
{
    return collect(Route::getRoutes()->getRoutes())
        ->first(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));
}

test('partner cannot open a foreign client', function () {
    Sanctum::actingAs($this->partner);

    $this->getJson("/api/clients/{$this->foreignClientId}")->assertNotFound();
    $this->getJson("/api/clients/getTransactions/{$this->foreignClientId}")->assertNotFound();
    $this->getJson("/api/organizations-v2/{$this->foreignOrgId}")->assertNotFound();
    $this->patchJson("/api/organizations/{$this->foreignOrgId}", [
        'name' => 'x', 'phone' => '1', 'address' => 'a',
    ])->assertNotFound();
});

test('partner cannot top up balance even of own client', function () {
    Sanctum::actingAs($this->partner);

    $this->postJson("/api/clients/create-transaction/{$this->ownClientId}", [
        'date' => '2026-12-01',
        'sum' => 500,
    ])->assertForbidden();

    $this->postJson("/api/clients/create-transaction/{$this->foreignClientId}", [
        'date' => '2026-12-01',
        'sum' => 500,
    ])->assertForbidden();

    expect(DB::table('transactions')->count())->toBe(0)
        ->and((float) DB::table('organizations')->where('id', $this->ownOrgId)->value('balance'))->toBe(100.0);
});

test('admin can top up balance', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson("/api/clients/create-transaction/{$this->ownClientId}", [
        'date' => '2026-12-01',
        'sum' => 500,
    ])->assertOk()->assertJson(['success' => true]);

    expect(DB::table('transactions')->where('client_id', $this->ownClientId)->count())->toBe(1)
        ->and((float) DB::table('organizations')->where('id', $this->ownOrgId)->value('balance'))->toBe(600.0);
});

test('partner and manager get 403 on admin operations', function (string $who) {
    Sanctum::actingAs($this->{$who});

    $client = $this->ownClientId;
    $org = $this->ownOrgId;

    $this->postJson("/api/clients/activation/{$client}")->assertForbidden();
    $this->patchJson("/api/clients/{$client}", ['name' => 'x', 'phone' => '1', 'tariff_id' => 1, 'sale_id' => 5])->assertForbidden();
    $this->postJson('/api/clients/store', [])->assertForbidden();
    $this->getJson('/api/partners')->assertForbidden();
    $this->postJson("/api/organizations/access/{$org}")->assertForbidden();
    $this->postJson("/api/organizations/{$client}", ['name' => 'Новая'])->assertForbidden();
    $this->postJson("/api/organizations/addPack/{$org}", ['pack_id' => 1, 'date' => '2026-12-01', 'amount' => 5])->assertForbidden();
    $this->deleteJson("/api/organizations/delete-pack/{$this->ownPackId}")->assertForbidden();
    $this->deleteJson("/api/organizations/{$org}")->assertForbidden();
    $this->getJson('/api/ai-subscription')->assertForbidden();
    $this->getJson('/api/referrals?client_id=' . $client)->assertForbidden();
    $this->postJson('/api/referrals', ['client_id' => $client])->assertForbidden();

    expect(DB::table('organization_packs')->count())->toBe(1)
        ->and(DB::table('organizations')->count())->toBe(2)
        ->and(DB::table('clients')->where('id', $client)->value('sale_id'))->toBeNull();
    Queue::assertNothingPushed();
})->with(['partner', 'manager']);

test('only a partner can take a demo client', function () {
    $demoClientId = DB::table('clients')->insertGetId([
        'name' => 'Демо', 'sub_domain' => 'demo', 'is_demo' => true, 'country_id' => 1,
    ]);
    $demoOrgId = DB::table('organizations')->insertGetId(['client_id' => $demoClientId, 'name' => 'Демо орг']);

    Sanctum::actingAs($this->manager);
    $this->postJson("/api/organizations-v2/{$demoOrgId}/become-partner")->assertForbidden();

    Sanctum::actingAs($this->pendingPartner);
    $this->postJson("/api/organizations-v2/{$demoOrgId}/become-partner")->assertForbidden();
    expect(DB::table('clients')->where('id', $demoClientId)->value('partner_id'))->toBeNull();

    Sanctum::actingAs($this->partner);
    $this->postJson("/api/organizations-v2/{$demoOrgId}/become-partner")->assertOk()->assertJson(['success' => true]);
    expect((int) DB::table('clients')->where('id', $demoClientId)->value('partner_id'))->toBe((int) $this->partner->id);
});

test('pending partner does not see client and demo lists', function () {
    Sanctum::actingAs($this->pendingPartner);

    $this->getJson('/api/organizations-demo-v2')->assertForbidden();
    $this->getJson('/api/clients')->assertForbidden();
});

test('invoice of a foreign offer is hidden and its customer cannot be changed', function () {
    $foreignPayment = DB::table('payments')->insertGetId(['name' => 'Чужой счёт', 'sum' => 10]);
    DB::table('commercial_offers')->insert([
        'organization_id' => $this->foreignOrgId,
        'partner_id' => $this->otherPartner->id,
        'created_by' => $this->otherPartner->id,
        'payment_id' => $foreignPayment,
    ]);
    $ownPayment = DB::table('payments')->insertGetId(['name' => 'Свой счёт', 'sum' => 10]);
    DB::table('commercial_offers')->insert([
        'organization_id' => $this->ownOrgId,
        'partner_id' => $this->partner->id,
        'created_by' => $this->partner->id,
        'payment_id' => $ownPayment,
    ]);

    Sanctum::actingAs($this->partner);

    $this->getJson("/api/client-payment/invoice/{$foreignPayment}")->assertNotFound();
    $this->postJson("/api/client-payment/invoice/{$foreignPayment}/email")->assertNotFound();
    $this->patchJson("/api/client-payment/invoice/{$foreignPayment}/customer", ['field' => 'INN', 'value' => '999'])
        ->assertNotFound();
    expect(DB::table('organizations')->where('id', $this->foreignOrgId)->value('INN'))->toBe('111');

    $this->patchJson("/api/client-payment/invoice/{$ownPayment}/customer", ['field' => 'INN', 'value' => '222'])
        ->assertOk()->assertJsonPath('customer.INN', '222');

    Sanctum::actingAs($this->admin);
    $this->patchJson("/api/client-payment/invoice/{$foreignPayment}/customer", ['field' => 'INN', 'value' => '333'])
        ->assertOk();
    expect(DB::table('organizations')->where('id', $this->foreignOrgId)->value('INN'))->toBe('333');
});

/*
 * Инвентаризация: каждый маршрут под auth:sanctum отнесён к группе. Новый маршрут без записи здесь
 * уронит тест — его нужно явно отнести к админским, партнёрским или общим.
 */
test('every sanctum route is classified', function () {
    $admin = [
        'POST api/clients/store', 'GET api/partners', 'PATCH api/clients/{client}',
        'POST api/clients/activation/{client}', 'POST api/clients/create-transaction/{id}',
        'POST api/organizations/access/{organization}', 'POST api/organizations/{client}',
        'POST api/organizations/addPack/{id}', 'DELETE api/organizations/delete-pack/{id}',
        'GET api/ai-subscription', 'GET api/ai-subscription/{aiSubscription}',
        'GET api/referrals', 'POST api/referrals',
    ];
    // Партнёрские: partner.approved на маршруте + владелец в контроллере.
    $partner = [
        'GET api/clients', 'GET api/clients/nfr', 'GET api/clients/{client}',
        'GET api/clients/getOrganizations/{client}', 'GET api/clients/getTransactions/{client}',
        'GET api/clients/getHistory/{client}', 'GET api/organizations-v2', 'GET api/organizations-active-v2',
        'GET api/organizations-inActive-v2', 'GET api/organizations-nfr-v2', 'GET api/organizations-demo-v2',
        'POST api/organizations-v2/{organization}/become-partner', 'GET api/organizations-v2/{organization}',
        'GET api/organizations', 'GET api/organizations/{organization}', 'PUT api/organizations/{organization}',
        'PATCH api/organizations/{organization}', 'DELETE api/organizations/{organization}',
        // routes/payments.php
        'GET api/accounts', 'GET api/client-payment/invoice/{payment}', 'POST api/client-payment/invoice/{payment}/email',
        'PATCH api/client-payment/invoice/{payment}/customer', 'GET api/commercial-foofers/{offer}/statuses',
        'POST api/commercial-foofers/{offer}/statuses', 'GET api/commercial-offers/{offer}/statuses',
        'POST api/commercial-offers/{offer}/statuses',
    ];
    // Любой вошедший: справочники, своё (профиль, свои заявки, своя сводка) и КП с проверками в контроллере.
    $any = [
        'GET api/countries', 'GET api/currencies', 'GET api/tariffs', 'GET api/businessType', 'GET api/sale',
        'GET api/partner-request', 'POST api/partner-request', 'GET api/partner-request/{partnerRequest}',
        'PATCH api/partner-request/{partnerRequest}', 'PATCH api/partner-request/change-status/{partnerRequest}',
        'GET api/dashboard', 'PATCH api/profile/change-password', 'PATCH api/profile/{user}',
        'POST api/commercial-foofers/payment', 'POST api/commercial-offers/payment',
        'GET api/commercial-foofers', 'POST api/commercial-foofers', 'GET api/commercial-foofers/connection-context/{organization}',
        'GET api/commercial-foofers/{commercialOffer}', 'PATCH api/commercial-foofers/{commercialOffer}',
        'DELETE api/commercial-foofers/{commercialOffer}',
        'GET api/commercial-offers', 'POST api/commercial-offers', 'GET api/commercial-offers/connection-context/{organization}',
        'GET api/commercial-offers/{commercialOffer}', 'PATCH api/commercial-offers/{commercialOffer}',
        'DELETE api/commercial-offers/{commercialOffer}',
        'GET api/application-data', 'GET api/application-data/organizations', 'GET api/application-data/partners',
    ];

    $actual = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $middleware = $route->gatherMiddleware();
        if (!in_array('auth:sanctum', $middleware, true)) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $actual["$method {$route->uri()}"] = $middleware;
        }
    }

    expect(array_keys($actual))->toEqualCanonicalizing(array_merge($admin, $partner, $any));

    foreach ($admin as $key) {
        expect($actual[$key])->toContain('role:admin');
    }
    foreach ($partner as $key) {
        expect($actual[$key])->toContain('partner.approved')->not->toContain('role:admin');
    }
    foreach ($any as $key) {
        expect($actual[$key])->not->toContain('role:admin');
    }
    expect($actual['POST api/organizations-v2/{organization}/become-partner'])->toContain('role:partner');
});
