<?php

use App\Http\Middleware\VerifyCsServiceToken;
use App\Http\Resources\Cs\ClientResource;
use App\Http\Resources\Cs\HealthSnapshotResource;
use App\Http\Resources\Cs\PartnerResource;
use App\Jobs\SendCsWebhookJob;
use App\Models\Client;
use App\Models\ClientHealthSnapshot;
use App\Models\User;
use App\Services\Cs\CsWebhookDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
 * Без боевой БД: токен, набор полей ресурсов, подпись и повтор вебхука.
 * БД недоступна (mysql на закрытом порту): грамматика нужна только для кастов дат, а запись в журнал
 * падает внутри IntegrationActionLogService и гасится.
 */
uses(TestCase::class);

beforeEach(function () {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.host' => '127.0.0.1',
        'database.connections.mysql.port' => 1,
        'database.connections.mysql.database' => 'cs_test_unreachable',
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'cs.token' => 'cs-test-token',
        'cs.allowed_ips' => [],
        'cs.webhook.url' => 'https://cs.test/api/webhooks/billing',
        'cs.webhook.secret' => 'whsec-test',
    ]);
});

function csRun(?string $bearer, ?string $actor = 'dev@example.com'): array
{
    $request = Request::create('/api/cs/v1/partners', 'GET');
    if ($bearer !== null) {
        $request->headers->set('Authorization', 'Bearer ' . $bearer);
    }
    if ($actor !== null) {
        $request->headers->set('X-CS-Actor', $actor);
    }
    $reached = false;
    $response = (new VerifyCsServiceToken())->handle($request, function () use (&$reached) {
        $reached = true;

        return response()->json(['ok' => true]);
    });

    return [$response->getStatusCode(), $reached, json_decode($response->getContent(), true), $request];
}

it('отклоняет запрос без токена', function () {
    [$status, $reached, $body] = csRun(null);
    expect($status)->toBe(401)->and($reached)->toBeFalse()->and($body)->toHaveKeys(['error', 'message']);
});

it('отклоняет чужой токен', function () {
    [$status, $reached] = csRun('wrong-token');
    expect($status)->toBe(401)->and($reached)->toBeFalse();
});

it('выключает API, если токен в env пуст, даже при пустом Bearer', function () {
    config(['cs.token' => '']);
    foreach (['', 'anything'] as $bearer) {
        [$status, $reached] = csRun($bearer);
        expect($status)->toBe(401)->and($reached)->toBeFalse();
    }
});

it('требует X-CS-Actor', function () {
    [$status, $reached, $body] = csRun('cs-test-token', null);
    expect($status)->toBe(400)->and($reached)->toBeFalse()->and($body['error'])->toBe('actor_required');
});

it('пускает с верным токеном и actor', function () {
    [$status, $reached, , $request] = csRun('cs-test-token');
    expect($status)->toBe(200)->and($reached)->toBeTrue()->and($request->attributes->get('cs_actor'))->toBe('dev@example.com');
});

it('учитывает белый список IP', function () {
    config(['cs.allowed_ips' => ['10.0.0.1']]);
    [$status] = csRun('cs-test-token');
    expect($status)->toBe(401);
});

it('ресурс клиента не отдаёт лишних полей', function () {
    $client = (new Client())->forceFill([
        'id' => 7, 'name' => 'Acme', 'sub_domain' => 'acme', 'phone' => '+998900000000', 'email' => 'a@example.com',
        'contact_person' => 'Иван', 'is_demo' => 0, 'is_active' => 1, 'balance' => '123.4500', 'INN' => '123456789',
        'address' => 'secret address', 'reject_cause' => 'x', 'sale_id' => 3, 'tariff_id' => 4, 'nfr' => 0,
    ]);
    $client->setRelation('partner', (new User())->forceFill(['id' => 2, 'name' => 'P', 'password' => 'hash', 'email' => 'p@example.com']));
    $client->setRelation('manager', (new User())->forceFill(['id' => 3, 'name' => 'M', 'email' => 'm@example.com', 'password' => 'hash']));

    $data = (new ClientResource($client))->resolve();

    expect(array_keys($data))->toEqualCanonicalizing([
        'id', 'name', 'sub_domain', 'phone', 'email', 'contact_person', 'partner', 'manager',
        'is_demo', 'is_active', 'city', 'created_at', 'updated_at',
    ]);
    expect($data['partner'])->toBe(['id' => 2, 'name' => 'P'])
        ->and(array_keys($data['manager']))->toBe(['id', 'name', 'email']);
    expect(json_encode($data))->not->toContain('hash')->not->toContain('secret address')->not->toContain('123.45');
});

it('ресурс партнёра отдаёт только id, name, phone, email', function () {
    $user = (new User())->forceFill(['id' => 1, 'name' => 'P', 'phone' => '1', 'email' => 'p@example.com', 'password' => 'hash', 'login' => 'l', 'sham_link' => 'x']);
    expect(array_keys((new PartnerResource($user))->resolve()))->toBe(['id', 'name', 'phone', 'email']);
});

it('ресурс здоровья отдаёт контрактные поля и не тащит сырые metrics целиком', function () {
    $s = (new ClientHealthSnapshot())->forceFill([
        'client_id' => 5, 'date' => '2026-12-09', 'client_type' => 'paid', 'color' => 'red', 'health_index' => 20,
        'logins_score' => 10, 'coverage_score' => 20, 'dialogs_score' => 30, 'entities_score' => 40,
        'reasons' => [['code' => 'x', 'text' => 'y']],
        'metrics' => ['users_total' => 5, 'activity' => ['active_users' => 2, 'active_user_days' => 9], 'weeks' => [['dialogs' => 1]], 'internal_dump' => 'zzz'],
    ]);
    $data = (new HealthSnapshotResource($s))->resolve();
    expect($data['deals_score'])->toBe(40.0)
        ->and($data['metrics'])->toBe(['users_total' => 5, 'active_users' => 2, 'active_user_days' => 9, 'weeks' => [['dialogs' => 1]]])
        ->and(json_encode($data))->not->toContain('zzz');
});

it('подпись вебхука: t=<unix>,v1=hmac_sha256("t.body")', function () {
    $sig = CsWebhookDispatcher::signature('{"a":1}', 1700000000, 'sec');
    expect($sig)->toBe('t=1700000000,v1=' . hash_hmac('sha256', '1700000000.{"a":1}', 'sec'));
});

it('вебхук уходит с валидной подписью и event_id', function () {
    Http::fake(['cs.test/*' => Http::response(['ok' => true], 200)]);
    $body = json_encode(['event_id' => 'e-1', 'event' => 'invoice.paid', 'data' => ['invoice_id' => 1]]);

    (new SendCsWebhookJob('e-1', 'invoice.paid', $body, null))->handle(app(\App\Services\IntegrationActionLogService::class));

    Http::assertSent(function ($request) use ($body) {
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('X-Signature')[0] ?? '', $m);

        return $request->url() === 'https://cs.test/api/webhooks/billing'
            && $request->body() === $body
            && !empty($m)
            && hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, 'whsec-test'), $m[2])
            && abs(time() - (int) $m[1]) < 5;
    });
});

it('при 500 от CS задача падает и будет повторена с нужными паузами', function () {
    Http::fake(['cs.test/*' => Http::response('boom', 500)]);
    $job = new SendCsWebhookJob('e-2', 'client.updated', '{"event_id":"e-2"}', null);

    expect(fn () => $job->handle(app(\App\Services\IntegrationActionLogService::class)))->toThrow(RuntimeException::class);
    expect($job->tries)->toBe(6)->and($job->backoff())->toBe([60, 300, 1800, 7200, 21600]);
});

it('при пустом CS_WEBHOOK_URL ничего не ставится в очередь', function () {
    \Illuminate\Support\Facades\Queue::fake();
    config(['cs.webhook.url' => '']);

    app(CsWebhookDispatcher::class)->dispatch('client.created', ['id' => 1], 1);

    \Illuminate\Support\Facades\Queue::assertNothingPushed();
});

it('при включённых вебхуках событие уходит в очередь один раз', function () {
    \Illuminate\Support\Facades\Queue::fake();

    app(CsWebhookDispatcher::class)->dispatch('invoice.paid', ['invoice_id' => 99], 1);

    \Illuminate\Support\Facades\Queue::assertPushed(SendCsWebhookJob::class, fn ($j) => $j->event === 'invoice.paid'
        && json_decode($j->body, true)['data'] === ['invoice_id' => 99]
        && preg_match('/^[0-9a-f-]{36}$/', json_decode($j->body, true)['event_id']));
});
