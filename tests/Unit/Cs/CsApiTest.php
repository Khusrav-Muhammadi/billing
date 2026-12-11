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
        'is_demo', 'nfr', 'is_active', 'organization_connection_status', 'city', 'created_at', 'updated_at',
    ]);
    expect($data['nfr'])->toBeFalse();
    expect((new ClientResource((clone $client)->forceFill(['nfr' => 1])))->resolve()['nfr'])->toBeTrue();
    expect($data['organization_connection_status'])->toBeNull();
    $client->setAttribute('organization_connection_status', 'disconnected');
    expect((new ClientResource($client))->resolve()['organization_connection_status'])->toBe('disconnected');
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

function fakeBuilder(?array $data = ['client_id' => 7]): \App\Services\Cs\CsWebhookPayloadBuilder
{
    $b = Mockery::mock(\App\Services\Cs\CsWebhookPayloadBuilder::class);
    $b->shouldReceive('build')->andReturn($data);

    return $b;
}

it('вебхук уходит с валидной подписью и event_id, payload собирается в job', function () {
    Http::fake(['cs.test/*' => Http::response(['ok' => true], 200)]);

    (new SendCsWebhookJob('e-1', 'subscription.updated', 7))->handle(app(\App\Services\IntegrationActionLogService::class), fakeBuilder());

    Http::assertSent(function ($request) {
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('X-Signature')[0] ?? '', $m);
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://cs.test/api/webhooks/billing'
            && $body['event_id'] === 'e-1' && $body['event'] === 'subscription.updated' && $body['data'] === ['client_id' => 7]
            && !empty($m)
            && hash_equals(hash_hmac('sha256', $m[1] . '.' . $request->body(), 'whsec-test'), $m[2])
            && abs(time() - (int) $m[1]) < 5;
    });
});

it('при 500 от CS задача падает и будет повторена с нужными паузами', function () {
    Http::fake(['cs.test/*' => Http::response('boom', 500)]);
    $job = new SendCsWebhookJob('e-2', 'client.updated', 7);

    expect(fn () => $job->handle(app(\App\Services\IntegrationActionLogService::class), fakeBuilder()))->toThrow(RuntimeException::class);
    expect($job->tries)->toBe(6)->and($job->backoff())->toBe([60, 300, 1800, 7200, 21600]);
});

it('вебхуки идут в отдельную очередь cs-webhooks с таймаутом 5 секунд', function () {
    expect((new SendCsWebhookJob('e', 'client.updated', 7))->queue)->toBe('cs-webhooks')
        ->and(config('cs.webhook.timeout'))->toBe(5);
});

it('если клиент пропал, job ничего не шлёт', function () {
    Http::fake();
    (new SendCsWebhookJob('e-3', 'subscription.updated', 999))->handle(app(\App\Services\IntegrationActionLogService::class), fakeBuilder(null));
    Http::assertNothingSent();
});

it('при пустом CS_WEBHOOK_URL ничего не ставится в очередь', function () {
    \Illuminate\Support\Facades\Queue::fake();
    config(['cs.webhook.url' => '']);

    app(CsWebhookDispatcher::class)->dispatch('client.created', 1);

    \Illuminate\Support\Facades\Queue::assertNothingPushed();
});

it('событие уходит в очередь один раз за окно, после старта job снова можно', function () {
    \Illuminate\Support\Facades\Queue::fake();
    \Illuminate\Support\Facades\Cache::flush();
    $d = app(CsWebhookDispatcher::class);

    $d->dispatch('subscription.updated', 7);
    $d->dispatch('subscription.updated', 7); // дубль в окне 30 с
    $d->dispatch('subscription.updated', 8); // другой клиент
    $d->dispatch('invoice.paid', 7, ['invoice_id' => 1]);
    $d->dispatch('invoice.paid', 7, ['invoice_id' => 2]); // другой счёт

    \Illuminate\Support\Facades\Queue::assertPushed(SendCsWebhookJob::class, 4);

    // job стартовал: окно закрыто, следующее изменение снова ставится
    Http::fake();
    (new SendCsWebhookJob('e', 'subscription.updated', 7))->handle(app(\App\Services\IntegrationActionLogService::class), fakeBuilder(null));
    $d->dispatch('subscription.updated', 7);
    \Illuminate\Support\Facades\Queue::assertPushed(SendCsWebhookJob::class, 5);
});

it('постановка идёт после коммита, а сбой очереди не доходит до платёжного кода', function () {
    $bus = Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
    $bus->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down'));
    app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
    \Illuminate\Support\Facades\Cache::flush();

    // DB::afterCommit без открытой транзакции выполняет колбэк сразу; исключение должно быть погашено
    app(CsWebhookDispatcher::class)->dispatch('client.updated', 7);

    expect(true)->toBeTrue();
});

it('слушатели внутри транзакции только ставят событие: расчёта подписки нет', function () {
    \Illuminate\Support\Facades\Queue::fake();
    \Illuminate\Support\Facades\Cache::flush();
    $subs = Mockery::mock(\App\Services\Cs\CsSubscriptionService::class);
    $subs->shouldNotReceive('forClient');
    $subs->shouldNotReceive('webhookPayload');
    app()->instance(\App\Services\Cs\CsSubscriptionService::class, $subs);

    app(CsWebhookDispatcher::class)->dispatch('subscription.updated', 7);

    \Illuminate\Support\Facades\Queue::assertPushed(SendCsWebhookJob::class, fn ($j) => $j->clientId === 7 && $j->event === 'subscription.updated');
});

it('PDF старого счёта без additional_data отдаёт 404 pdf_unavailable', function () {
    $controller = app(\App\Http\Controllers\Cs\CsController::class);

    $r = $controller->pdfProblem((new \App\Models\Invoice())->forceFill(['id' => 1, 'additional_data' => null]));
    expect($r->getStatusCode())->toBe(404)->and(json_decode($r->getContent(), true)['error'])->toBe('pdf_unavailable');

    $ok = $controller->pdfProblem((new \App\Models\Invoice())->forceFill(['id' => 2, 'additional_data' => json_encode(['invoice_number' => '000002'])]));
    expect($ok)->toBeNull();
});

it('ошибки 429, 404 и 500 на /api/cs/v1 приходят JSON {error, message}', function () {
    $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
    $request = Request::create('/api/cs/v1/clients', 'GET');

    $cases = [
        [new \Illuminate\Http\Exceptions\ThrottleRequestsException('x'), 429, 'rate_limited'],
        [new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException(), 404, 'not_found'],
        [new RuntimeException('secret detail'), 500, 'server_error'],
    ];
    foreach ($cases as [$e, $status, $code]) {
        $r = $handler->render($request, $e);
        $body = json_decode($r->getContent(), true);
        expect($r->getStatusCode())->toBe($status)->and($body['error'])->toBe($code)->and($r->getContent())->not->toContain('secret detail');
    }
});

it('подключение клиента: последняя запись организации, connected — если подключена хоть одна организация', function () {
    $r = fn (int $c, int $o, string $s) => (object) ['client_id' => $c, 'organization_id' => $o, 'status' => $s];
    expect(\App\Services\Cs\CsConnectionStatus::fold([
        $r(1, 10, 'connected'), $r(1, 10, 'disconnected'),   // клиент 1: отключён последней записью
        $r(2, 20, 'disconnected'), $r(2, 21, 'connected'),   // клиент 2: одна из организаций подключена
        $r(3, 30, 'disconnected'), $r(3, 30, 'connected'),   // клиент 3: переподключён
    ]))->toBe([1 => 'disconnected', 2 => 'connected', 3 => 'connected'])
        ->and(\App\Services\Cs\CsConnectionStatus::fold([]))->toBe([]);
});
