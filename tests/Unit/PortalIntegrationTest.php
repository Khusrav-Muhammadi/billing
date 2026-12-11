<?php

use App\Models\PortalSession;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Monolog\Handler\NullHandler;
use Tests\Support\FakePortal;
use Tests\TestCase;

/*
 * T20: портал сотрудников — Provisioning API billing и partners, вход в админку через портал (без повторного подтверждения входа),
 * back-channel logout, обмен id_token кабинета партнёров на токен API.
 * Изолированная sqlite :memory: со своими таблицами, без миграций.
 */

uses(TestCase::class);

const BILLING_TOKEN = 'portal-billing-service-token';
const PARTNERS_TOKEN = 'portal-partners-service-token';
const PARTNERS_PORTAL_TOKEN = 'partners-cabinet-token';

beforeEach(function () {
    config()->set('database.default', 'sqlite');
    config()->set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    Event::fake();
    Queue::fake();

    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'cache.default' => 'array',
        'session.driver' => 'array',
        'logging.channels.portal' => ['driver' => 'monolog', 'handler' => NullHandler::class],
        'portal.service_tokens.billing' => BILLING_TOKEN,
        'portal.service_tokens.partners' => PARTNERS_TOKEN,
        'portal.allowed_ips' => '',
        'portal.sso.enabled' => false,
        'portal.partners.enabled' => false,
        'partners_portal.token' => PARTNERS_PORTAL_TOKEN,
    ]);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('login');
        $table->string('email')->unique();
        $table->string('password');
        $table->rememberToken();
        $table->string('role')->default('user');
        $table->string('status')->nullable();
        $table->string('approval_status')->default('approved');
        $table->unsignedBigInteger('country_id')->nullable();
        $table->unsignedBigInteger('partner_id')->nullable();
        $table->uuid('portal_uuid')->nullable()->unique();
        $table->boolean('portal_billing_active')->nullable();
        $table->boolean('portal_partners_active')->nullable();
        $table->timestamps();
    });
    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->id();
        $table->morphs('tokenable');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });
    Schema::create('portal_sessions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('sub');
        $table->string('sid')->nullable();
        $table->string('session_id');
        $table->timestamp('revoked_at')->nullable();
        $table->timestamps();
    });
    Schema::create('countries', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->unsignedBigInteger('currency_id')->nullable();
    });
    Schema::create('currencies', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('symbol_code')->nullable();
    });
    Schema::create('partner_procents', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('partner_id');
        $table->timestamps();
    });

    // Страница админки для проверки сессии (web + auth).
    Route::middleware(['web', 'auth'])->get('/__portal-test', fn () => 'ok');
});

function makeUser(array $attributes = []): User
{
    $user = new User;
    $user->forceFill(array_merge([
        'name' => 'Сотрудник',
        'login' => 'staff'.Str::random(4),
        'email' => Str::random(6).'@example.test',
        'password' => 'secret-password',
        'role' => 'admin',
    ], $attributes))->save();

    return $user->refresh();
}

function portal(string $method, string $uri, array $data = [], string $token = BILLING_TOKEN)
{
    return test()->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Portal-Actor' => 'admin@portal.test'])
        ->json($method, $uri, $data);
}

// ---------------------------------------------------------------- Provisioning API

it('provisioning: без токена и с чужим токеном — 401, токен billing не открывает partners', function () {
    $this->getJson('/api/portal/v1/roles')->assertStatus(401)->assertJsonPath('error', 'unauthorized');
    portal('GET', '/api/portal/v1/roles', [], 'wrong')->assertStatus(401);
    portal('GET', '/api/portal/partners/v1/roles', [], BILLING_TOKEN)->assertStatus(401);
    portal('GET', '/api/portal/v1/roles', [], PARTNERS_TOKEN)->assertStatus(401);

    config(['portal.service_tokens.billing' => '']);
    portal('GET', '/api/portal/v1/roles', [], '')->assertStatus(401);
});

it('provisioning: роли — только роль сотрудника admin', function () {
    portal('GET', '/api/portal/v1/roles')->assertOk()
        ->assertJsonCount(1)->assertJsonPath('0.key', 'admin')->assertJsonPath('0.name', 'Администратор биллинга');
    portal('GET', '/api/portal/partners/v1/roles', [], PARTNERS_TOKEN)->assertOk()
        ->assertJsonCount(1)->assertJsonPath('0.key', 'admin')->assertJsonPath('0.name', 'Администратор партнёрской программы');
});

it('provisioning: PUT создаёт сотрудника без известного пароля, повтор идемпотентен', function () {
    $uuid = (string) Str::uuid();
    $body = ['email' => 'New.Staff@Example.test', 'name' => 'Новый Сотрудник', 'role' => 'admin', 'active' => true];

    $res = portal('PUT', "/api/portal/v1/users/{$uuid}", $body)->assertOk()
        ->assertJsonPath('portal_uuid', $uuid)->assertJsonPath('role', 'admin');
    portal('PUT', "/api/portal/v1/users/{$uuid}", $body)->assertOk()->assertJsonPath('id', $res->json('id'));

    $user = User::query()->findOrFail($res->json('id'));
    expect(User::query()->count())->toBe(1)
        ->and($user->email)->toBe('new.staff@example.test')
        ->and($user->login)->toBe('new.staff@example.test')
        ->and($user->role)->toBe('admin')
        ->and($user->portal_billing_active)->toBeTrue()
        ->and($user->portal_partners_active)->toBeNull()
        ->and(Hash::check('', $user->password))->toBeFalse();

    portal('GET', "/api/portal/v1/users/{$uuid}")->assertOk()->assertJsonPath('active', true)->assertJsonPath('email', 'new.staff@example.test');
    portal('GET', "/api/portal/partners/v1/users/{$uuid}", [], PARTNERS_TOKEN)->assertOk()->assertJsonPath('active', false);
});

it('provisioning: существующий админ находится по email и привязывается, логин и пароль не меняются', function () {
    $admin = makeUser(['email' => 'boss@example.test', 'login' => 'boss']);
    $uuid = (string) Str::uuid();

    portal('PUT', "/api/portal/partners/v1/users/{$uuid}", ['email' => 'BOSS@example.test', 'name' => 'Босс', 'role' => 'admin'], PARTNERS_TOKEN)
        ->assertOk()->assertJsonPath('id', $admin->id);

    $admin->refresh();
    expect($admin->portal_uuid)->toBe($uuid)
        ->and($admin->login)->toBe('boss')
        ->and(Hash::check('secret-password', $admin->password))->toBeTrue()
        ->and($admin->portal_partners_active)->toBeTrue()
        ->and($admin->portal_billing_active)->toBeNull();
});

it('provisioning: партнёров, менеджеров и клиентов портал не трогает — email_conflict', function (string $role) {
    $partner = makeUser(['email' => 'partner@example.test', 'role' => $role]);

    portal('PUT', '/api/portal/v1/users/'.Str::uuid(), ['email' => 'partner@example.test', 'name' => 'X', 'role' => 'admin'])
        ->assertStatus(422)->assertJsonPath('error', 'email_conflict');

    expect($partner->refresh()->portal_uuid)->toBeNull()->and($partner->role)->toBe($role);
})->with(['partner', 'manager', 'user']);

it('provisioning: ошибки контракта', function () {
    $uuid = (string) Str::uuid();
    portal('PUT', "/api/portal/v1/users/{$uuid}", ['email' => 'a@example.test', 'name' => 'A', 'role' => 'partner'])
        ->assertStatus(404)->assertJsonPath('error', 'role_not_found');
    portal('PUT', '/api/portal/v1/users/not-a-uuid', ['email' => 'a@example.test', 'name' => 'A', 'role' => 'admin'])
        ->assertStatus(422)->assertJsonPath('error', 'invalid_portal_uuid');
    portal('PUT', "/api/portal/v1/users/{$uuid}", ['name' => 'A', 'role' => 'admin'])
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    portal('GET', "/api/portal/v1/users/{$uuid}")->assertStatus(404)->assertJsonPath('error', 'user_not_found');

    // email привязан к другому сотруднику портала
    makeUser(['email' => 'taken@example.test', 'portal_uuid' => (string) Str::uuid()]);
    portal('PUT', "/api/portal/v1/users/{$uuid}", ['email' => 'taken@example.test', 'name' => 'A', 'role' => 'admin'])
        ->assertStatus(422)->assertJsonPath('error', 'email_conflict');
});

it('provisioning: DELETE billing закрывает админку (и вход паролем), токены — если нет доступа к кабинету', function () {
    $uuid = (string) Str::uuid();
    $user = makeUser(['email' => 'staff@example.test', 'login' => 'staff', 'portal_uuid' => $uuid, 'portal_billing_active' => true]);
    $user->createToken('PartnerToken');
    $row = PortalSession::query()->create(['user_id' => $user->id, 'sub' => $uuid, 'sid' => 's1', 'session_id' => 'sess-1']);

    // Вошёл паролем — сессия живая
    $this->post('/login', ['login' => 'staff', 'password' => 'secret-password'])->assertRedirect('/dashboard');
    $this->get('/__portal-test')->assertOk();

    portal('DELETE', "/api/portal/v1/users/{$uuid}")->assertOk()->assertJson(['id' => $user->id, 'portal_uuid' => $uuid, 'active' => false]);
    portal('DELETE', "/api/portal/v1/users/{$uuid}")->assertOk();
    portal('DELETE', '/api/portal/v1/users/'.Str::uuid())->assertOk()->assertJsonPath('id', null);

    expect($user->refresh()->portal_billing_active)->toBeFalse()
        ->and($row->refresh()->revoked_at)->not->toBeNull()
        ->and($user->tokens()->count())->toBe(0);

    // Сессия по паролю закрыта на следующем запросе (новый запрос — пользователь перечитывается из БД),
    // повторный вход паролем не пускает
    app('auth')->forgetGuards();
    $this->get('/__portal-test')->assertRedirect('/login');
    $this->assertGuest();
    $this->post('/login', ['login' => 'staff', 'password' => 'secret-password'])->assertSessionHasErrors('login');
    $this->assertGuest();
});

it('provisioning: DELETE billing не трогает токены, если доступ к кабинету партнёров выдан', function () {
    $uuid = (string) Str::uuid();
    $user = makeUser(['portal_uuid' => $uuid, 'portal_billing_active' => true, 'portal_partners_active' => true]);
    $user->createToken('portal-partners');

    portal('DELETE', "/api/portal/v1/users/{$uuid}")->assertOk();
    expect($user->tokens()->count())->toBe(1);
});

it('provisioning: DELETE partners удаляет токены API и закрывает /api/login, биллинг не трогает', function () {
    $uuid = (string) Str::uuid();
    $user = makeUser(['login' => 'pstaff', 'portal_uuid' => $uuid, 'portal_billing_active' => true, 'portal_partners_active' => true]);
    $user->createToken('PartnerToken');
    $user->createToken('portal-partners');

    $this->postJson('/api/login', ['login' => 'pstaff', 'password' => 'secret-password'])->assertOk();

    portal('DELETE', "/api/portal/partners/v1/users/{$uuid}", [], PARTNERS_TOKEN)->assertOk();

    $user->refresh();
    expect($user->portal_partners_active)->toBeFalse()
        ->and($user->portal_billing_active)->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
    $this->postJson('/api/login', ['login' => 'pstaff', 'password' => 'secret-password'])->assertStatus(401);

    // Повторная выдача снова открывает
    portal('PUT', "/api/portal/partners/v1/users/{$uuid}", ['email' => $user->email, 'name' => $user->name, 'role' => 'admin'], PARTNERS_TOKEN)->assertOk();
    $this->postJson('/api/login', ['login' => 'pstaff', 'password' => 'secret-password'])->assertOk();
});

it('provisioning: PUT active=false равносилен отзыву', function () {
    $uuid = (string) Str::uuid();
    portal('PUT', "/api/portal/v1/users/{$uuid}", ['email' => 'x@example.test', 'name' => 'X', 'role' => 'admin', 'active' => false])->assertOk();

    expect(User::query()->where('portal_uuid', $uuid)->first()?->portal_billing_active)->toBeFalse();
});

// ---------------------------------------------------------------- Вход в админку через портал

/**
 * @return array<string, string>
 */
function billingSsoStart(): array
{
    $res = test()->get('/auth/portal/redirect')->assertRedirect();
    $location = (string) $res->headers->get('Location');
    expect($location)->toStartWith(FakePortal::ISSUER.'/oauth/authorize?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

    /** @var array<string, string> $q */
    return $q;
}

it('SSO выключен: кнопки нет, маршруты — 404', function () {
    config(['portal.sso.client_secret' => 'x']);

    expect($this->get('/login')->assertOk()->getContent())->not->toContain('Войти через портал');
    $this->get('/auth/portal/redirect')->assertNotFound();
    $this->get('/auth/portal/callback?code=x&state=y')->assertNotFound();
    $this->postJson('/api/auth/portal/backchannel-logout', ['logout_token' => 'x'])->assertNotFound();
});

it('SSO: кнопка на экране входа, redirect с PKCE S256, state, nonce, без max_age', function () {
    FakePortal::configure();

    expect($this->get('/login')->assertOk()->getContent())->toContain('Войти через портал');

    $q = billingSsoStart();
    $pending = session('portal.oidc');
    expect($q['client_id'])->toBe('billing')
        ->and($q['response_type'])->toBe('code')
        ->and($q['redirect_uri'])->toBe(route('portal.callback'))
        ->and($q)->not->toHaveKey('max_age')
        ->and($q['code_challenge_method'])->toBe('S256')
        ->and($q['state'])->toBe($pending['state'])
        ->and($q['nonce'])->toBe($pending['nonce'])
        ->and($q['code_challenge'])->toBe(rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='));
});

it('SSO: callback — вход сотрудника по sub на дашборд, сессия портала записана', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    $user = makeUser(['portal_uuid' => $uuid, 'portal_billing_active' => true]);

    $q = billingSsoStart();
    $verifier = session('portal.oidc')['verifier'];
    FakePortal::$idToken = FakePortal::idToken($uuid, $q['nonce'], ['sid' => 'portal-sid-1']);

    $this->get('/auth/portal/callback?code=the-code&state='.$q['state'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    Http::assertSent(fn (HttpRequest $r) => $r->url() === FakePortal::ISSUER.'/oauth/token'
        && $r['code'] === 'the-code' && $r['code_verifier'] === $verifier && $r['client_id'] === 'billing');

    $row = PortalSession::query()->firstOrFail();
    expect($row->sid)->toBe('portal-sid-1')->and(session('portal.session'))->toBe($row->id);
    $this->get('/__portal-test')->assertOk();

    // Уже вошёл: плитка портала (/auth/portal/redirect) ведёт на дашборд
    $this->get('/auth/portal/redirect')->assertRedirect('/dashboard');
});

it('SSO: давний вход в портал (auth_time 2 часа назад) — вход без повторного подтверждения', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    $user = makeUser(['portal_uuid' => $uuid, 'portal_billing_active' => true]);

    $q = billingSsoStart();
    FakePortal::$idToken = FakePortal::idToken($uuid, $q['nonce'], ['auth_time' => time() - 7200]);

    $this->get('/auth/portal/callback?code=the-code&state='.$q['state'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

dataset('отказы входа в биллинг', [
    'чужой nonce' => [fn (string $sub, string $nonce) => FakePortal::idToken($sub, 'other')],
    'чужой aud' => [fn (string $sub, string $nonce) => FakePortal::idToken($sub, $nonce, ['aud' => 'partners'])],
    'чужой iss' => [fn (string $sub, string $nonce) => FakePortal::idToken($sub, $nonce, ['iss' => 'https://evil.test'])],
    'ключ не из JWKS' => [fn (string $sub, string $nonce) => FakePortal::idToken($sub, $nonce, [], 'rogue')],
    'истёк' => [fn (string $sub, string $nonce) => FakePortal::idToken($sub, $nonce, ['iat' => time() - 900, 'exp' => time() - 600])],
]);

it('SSO: плохой id_token не пускает', function (Closure $make) {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    makeUser(['portal_uuid' => $uuid, 'portal_billing_active' => true]);

    $q = billingSsoStart();
    FakePortal::$idToken = $make($uuid, $q['nonce']);

    $this->get('/auth/portal/callback?code=c&state='.$q['state'])->assertRedirect('/login')->assertSessionHas('error');
    $this->assertGuest();
})->with('отказы входа в биллинг');

it('SSO: не сотрудник, доступ не выдан или отозван, неизвестный sub — не пускает', function (array $attributes) {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    makeUser(array_merge(['portal_uuid' => $uuid], $attributes));

    $q = billingSsoStart();
    FakePortal::$idToken = FakePortal::idToken($attributes === [] ? (string) Str::uuid() : $uuid, $q['nonce']);

    $this->get('/auth/portal/callback?code=c&state='.$q['state'])->assertRedirect('/login')->assertSessionHas('error');
    $this->assertGuest();
})->with([
    'партнёр' => [['role' => 'partner', 'portal_billing_active' => true]],
    'доступ не выдан' => [['portal_billing_active' => null]],
    'доступ отозван' => [['portal_billing_active' => false]],
    'неизвестный sub' => [[]],
]);

it('SSO: чужой state и повтор callback не проходят', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    makeUser(['portal_uuid' => $uuid, 'portal_billing_active' => true]);
    $q = billingSsoStart();
    FakePortal::$idToken = FakePortal::idToken($uuid, $q['nonce']);

    $this->get('/auth/portal/callback?code=c&state=wrong')->assertSessionHas('error');
    $this->get('/auth/portal/callback?code=c&state='.$q['state'])->assertSessionHas('error');
    $this->assertGuest();
});

it('back-channel logout закрывает сессию, открытую через портал; повтор jti и мусор — 400', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    makeUser(['portal_uuid' => $uuid, 'portal_billing_active' => true]);
    $q = billingSsoStart();
    FakePortal::$idToken = FakePortal::idToken($uuid, $q['nonce'], ['sid' => 'sid-77']);
    $this->get('/auth/portal/callback?code=c&state='.$q['state'])->assertRedirect('/dashboard');

    $token = FakePortal::logoutToken($uuid, 'sid-77');
    $this->post('/api/auth/portal/backchannel-logout', ['logout_token' => $token])->assertOk();
    $this->post('/api/auth/portal/backchannel-logout', ['logout_token' => $token])->assertStatus(400);
    $this->post('/api/auth/portal/backchannel-logout', ['logout_token' => 'garbage'])->assertStatus(400);
    $this->post('/api/auth/portal/backchannel-logout', ['logout_token' => FakePortal::logoutToken($uuid, null, ['aud' => 'partners'])])->assertStatus(400);

    expect(PortalSession::query()->firstOrFail()->revoked_at)->not->toBeNull();
    $this->get('/__portal-test')->assertRedirect('/login');
    $this->assertGuest();
});

// ---------------------------------------------------------------- Кабинет партнёров: id_token → токен API

function partnersIdToken(string $sub, string $nonce = 'n-1', array $overrides = []): string
{
    return FakePortal::idToken($sub, $nonce, array_merge(['aud' => 'partners'], $overrides));
}

it('кабинет: обмен id_token на токен API только с X-Partners-Token и включённым флагом', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    makeUser(['portal_uuid' => $uuid, 'portal_partners_active' => true]);

    $this->postJson('/api/portal/partners/sso-session', ['id_token' => partnersIdToken($uuid), 'nonce' => 'n-1'])->assertStatus(401);
    $this->withHeaders(['X-Partners-Token' => 'wrong'])
        ->postJson('/api/portal/partners/sso-session', ['id_token' => partnersIdToken($uuid), 'nonce' => 'n-1'])->assertStatus(401);

    config(['portal.partners.enabled' => false]);
    $this->withHeaders(['X-Partners-Token' => PARTNERS_PORTAL_TOKEN])
        ->postJson('/api/portal/partners/sso-session', ['id_token' => partnersIdToken($uuid), 'nonce' => 'n-1'])->assertNotFound();
});

it('кабинет: проверенный id_token → токен API и пользователь, как у /api/login; повтор — 401', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    $user = makeUser(['portal_uuid' => $uuid, 'portal_partners_active' => true]);
    $idToken = partnersIdToken($uuid);

    $res = $this->withHeaders(['X-Partners-Token' => PARTNERS_PORTAL_TOKEN])
        ->postJson('/api/portal/partners/sso-session', ['id_token' => $idToken, 'nonce' => 'n-1'])
        ->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonPath('user.role', 'admin')->assertJsonPath('sub', $uuid);

    expect($res->json('token'))->toBeString()->not->toBe('')
        ->and($res->json('user'))->not->toHaveKey('portal_uuid')
        ->and($user->tokens()->where('name', 'portal-partners')->count())->toBe(1);

    $this->withHeaders(['X-Partners-Token' => PARTNERS_PORTAL_TOKEN])
        ->postJson('/api/portal/partners/sso-session', ['id_token' => $idToken, 'nonce' => 'n-1'])->assertStatus(401);
});

it('кабинет: чужой aud, nonce, неактивный доступ и не сотрудник — отказ', function () {
    FakePortal::configure();
    $uuid = (string) Str::uuid();
    makeUser(['portal_uuid' => $uuid, 'portal_partners_active' => true, 'portal_billing_active' => true]);
    $call = fn (string $token, string $nonce = 'n-1') => $this->withHeaders(['X-Partners-Token' => PARTNERS_PORTAL_TOKEN])
        ->postJson('/api/portal/partners/sso-session', ['id_token' => $token, 'nonce' => $nonce]);

    // id_token биллинга (aud=billing) в кабинет не меняется
    $call(FakePortal::idToken($uuid, 'n-1'))->assertStatus(401);
    $call(partnersIdToken($uuid), 'other')->assertStatus(401);

    $off = (string) Str::uuid();
    makeUser(['portal_uuid' => $off, 'portal_partners_active' => false]);
    $call(partnersIdToken($off))->assertStatus(403);

    $partner = (string) Str::uuid();
    makeUser(['portal_uuid' => $partner, 'role' => 'partner', 'portal_partners_active' => true]);
    $call(partnersIdToken($partner))->assertStatus(403);
});
