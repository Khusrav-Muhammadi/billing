<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/*
 * Эндпоинты CS для экранов «Здоровье клиентов» и «Активность» на отдельной БД (не общей).
 * БД: CS_TEST_DB_HOST/PORT/USERNAME/PASSWORD/DATABASE, по умолчанию 127.0.0.1:33199 root, билд-БД billing_cs_test.
 * Нет MySQL — тест пропускается. Создаёт только три таблицы, которые читают эндпоинты.
 *
 * tests/Fixtures/cs_activity_reconcile.json — общий файл сверки с cs-app: те же снимки, те же ожидаемые агрегаты.
 */
uses(TestCase::class);

const CS_ACT_FIXTURE = __DIR__ . '/../../Fixtures/cs_activity_reconcile.json';

beforeEach(function () {
    $db = env('CS_TEST_DB_DATABASE', 'billing_cs_test');
    $conn = [
        'driver' => 'mysql',
        'host' => env('CS_TEST_DB_HOST', '127.0.0.1'),
        'port' => env('CS_TEST_DB_PORT', '33199'),
        'username' => env('CS_TEST_DB_USERNAME', 'root'),
        'password' => env('CS_TEST_DB_PASSWORD', ''),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ];
    try {
        $pdo = new PDO("mysql:host={$conn['host']};port={$conn['port']}", $conn['username'], $conn['password'], [PDO::ATTR_TIMEOUT => 2]);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db}`");
    } catch (Throwable $e) {
        $this->markTestSkipped('Нет тестовой MySQL для CS API: ' . $e->getMessage());
    }

    config([
        'database.connections.cs_test' => $conn + ['database' => $db],
        'database.default' => 'cs_test',
        'cs.token' => 'cs-test-token',
        'cs.allowed_ips' => [],
        'cs.rate_limit' => 10000,
    ]);
    DB::purge('cs_test');

    Schema::dropIfExists('client_health_snapshots');
    Schema::dropIfExists('clients');
    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('role')->nullable();
        $t->timestamps();
    });
    Schema::create('clients', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('sub_domain')->nullable();
        $t->unsignedBigInteger('partner_id')->nullable();
        $t->unsignedBigInteger('manager_id')->nullable();
        $t->timestamps();
    });
    Schema::create('client_health_snapshots', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('client_id');
        $t->date('date');
        $t->string('client_type', 10);
        $t->decimal('logins_score', 5, 1)->nullable();
        $t->decimal('coverage_score', 5, 1)->nullable();
        $t->decimal('dialogs_score', 5, 1)->nullable();
        $t->decimal('entities_score', 5, 1)->nullable();
        $t->unsignedTinyInteger('health_index');
        $t->string('color', 10);
        $t->json('reasons')->nullable();
        $t->string('reason_text', 500)->nullable();
        $t->date('paid_until')->nullable();
        $t->date('period_started_at')->nullable();
        $t->json('metrics')->nullable();
        $t->timestamps();
        $t->unique(['client_id', 'date']);
    });

    $f = json_decode(file_get_contents(CS_ACT_FIXTURE), true);
    Carbon::setTestNow(Carbon::parse($f['now'] . ' 12:00:00'));
    DB::table('users')->insert(['id' => 7, 'name' => 'Партнёр Семь', 'role' => 'partner']);
    foreach ($f['clients'] as $c) {
        DB::table('clients')->insert(['id' => $c['client_id'], 'name' => $c['name'], 'sub_domain' => $c['sub_domain'], 'partner_id' => $c['partner_id']]);
    }
    foreach ($f['snapshots'] as $s) {
        DB::table('client_health_snapshots')->insert($s + [
            'logins_score' => 50, 'coverage_score' => 40, 'dialogs_score' => null, 'entities_score' => null,
            'reasons' => json_encode([['code' => 'no_logins', 'text' => '7 дней никто не заходил'], ['code' => 'tracking', 'text' => 'служебное']]),
            'reason_text' => '7 дней никто не заходил',
            'paid_until' => '2026-12-31',
            'metrics' => json_encode(['users_total' => 4, 'activity' => ['active_users' => 2, 'active_user_days' => 5]]),
        ]);
    }
});

afterEach(fn () => Carbon::setTestNow());

function csGet(string $uri): \Illuminate\Testing\TestResponse
{
    return test()->withHeaders(['Authorization' => 'Bearer cs-test-token', 'X-CS-Actor' => 'test@example.com'])->getJson('/api/cs/v1/' . $uri);
}

it('activity отдаёт тот же ряд, что страница client-activity, и совпадает с файлом сверки', function () {
    $f = json_decode(file_get_contents(CS_ACT_FIXTURE), true);
    foreach (['all' => '', 'paid' => '&type=paid', 'demo' => '&type=demo'] as $key => $q) {
        $r = csGet('activity?days=14' . $q)->assertOk()->json('data');
        $page = app(\App\Services\ClientHealth\ClientHealthReadService::class)->activitySeries($key === 'all' ? null : $key, 14);
        expect($r['series'])->toEqual($page)
            ->and($r['latest'])->toEqual($page[array_key_last($page)])
            ->and($r['date'])->toBe('2026-12-09')
            ->and($r['series'])->toEqual($f['expected'][$key]);
    }
});

it('health/clients — список последнего дня, счётчики и строка как на странице', function () {
    $r = csGet('health/clients')->assertOk()->json();
    expect($r['meta']['date'])->toBe('2026-12-09')
        ->and($r['meta']['total'])->toBe(13)
        ->and(array_sum($r['meta']['counts']))->toBe(13)
        ->and(array_keys($r['meta']['counts']))->toBe(['red', 'yellow', 'grey', 'green']);
    $row = $r['data'][0];
    expect(array_keys($row))->toBe(['client_id', 'name', 'sub_domain', 'date', 'client_type', 'color', 'health_index', 'scores', 'reason', 'paid_until', 'days_left', 'partner', 'manager'])
        ->and($row['reason'])->toBe('7 дней никто не заходил')
        ->and($row['days_left'])->toBe(22)
        ->and($row['scores'])->toBe(['logins' => 50, 'coverage' => 40, 'dialogs' => null, 'entities' => null]);
    // красные сверху, внутри цвета — по индексу
    $colors = array_column($r['data'], 'color');
    $order = array_flip(['red', 'yellow', 'grey', 'green']);
    $sorted = $colors;
    usort($sorted, fn ($a, $b) => $order[$a] <=> $order[$b]);
    expect($colors)->toBe($sorted);

    $partner = csGet('health/clients?partner=7&type=paid')->assertOk()->json();
    expect(collect($partner['data'])->pluck('partner.id')->unique()->all())->toBe([7])
        ->and(collect($partner['data'])->pluck('client_type')->unique()->all())->toBe(['paid'])
        ->and(array_sum($partner['meta']['counts']))->toBe($partner['meta']['total']);

    csGet('health/clients?partner=abc')->assertStatus(422)->assertJsonPath('error', 'validation_failed');
});

it('health/snapshots — все дни окна постранично', function () {
    $p1 = csGet('health/snapshots?days=14&per_page=50')->assertOk()->json();
    $p2 = csGet('health/snapshots?days=14&per_page=50&page=2')->assertOk()->json();
    expect($p1['meta']['total'])->toBe(66)->and($p1['meta']['last_page'])->toBe(2)
        ->and(count($p1['data']) + count($p2['data']))->toBe(66)
        ->and($p1['data'][0]['date'])->toBe('2026-12-05')
        ->and($p1['meta']['latest_date'])->toBe('2026-12-09');
    expect(csGet('health/snapshots?from=2026-12-09')->json('meta.total'))->toBe(13);
});

it('clients/{id}/health/history — дни клиента свежими сверху, с метриками', function () {
    $r = csGet('clients/101/health/history?days=30')->assertOk()->json('data');
    expect($r)->toHaveCount(5)->and($r[0]['date'])->toBe('2026-12-09')
        ->and($r[0]['metrics'])->toBe(['users_total' => 4, 'active_users' => 2, 'active_user_days' => 5])
        ->and($r[0]['reasons'][0]['text'])->toBe('7 дней никто не заходил');
    csGet('clients/999/health/history')->assertNotFound()->assertJsonPath('error', 'not_found');
});

it('без токена не пускает', function () {
    $this->getJson('/api/cs/v1/activity')->assertStatus(401);
});
