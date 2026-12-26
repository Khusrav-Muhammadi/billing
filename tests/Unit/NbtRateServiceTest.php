<?php

use App\Services\Currency\NbtRateService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 06:05:00');
    V::up();
    Http::preventStrayRequests();
    $this->feed = fn (string $usd) => Http::fake(['nbt.test/*' => Http::response('<?xml version="1.0" encoding="utf-8" ?><ValCurs Date="2026-12-26" name="x">'
        . '<Valute ID="860"><CharCode>UZS</CharCode><Nominal>1000</Nominal><Name>Сум</Name><Value>0.7800</Value></Valute>'
        . "<Valute ID=\"840\"><CharCode>USD</CharCode><Nominal>1</Nominal><Name>Доллар США</Name><Value>{$usd}</Value></Valute></ValCurs>")]);
});

afterEach(fn () => Carbon::setTestNow());

it('пишет курс Нацбанка новой строкой, старые не меняет, повтор за день ничего не добавляет', function () {
    ($this->feed)('9.2518');

    expect(app(NbtRateService::class)->syncUsd())->toBe(['date' => '2026-12-26', 'rate' => 9.2518, 'created' => true])
        ->and(app(NbtRateService::class)->syncUsd()['created'])->toBeFalse()
        ->and(DB::table('currency_rates')->orderBy('id')->pluck('rate')->map(fn ($r) => (float) $r)->all())->toBe([9.0077, 9.2518]);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'date=2026-12-26'));
});

it('введённый вручную курс на сегодня не перебивается', function () {
    ($this->feed)('9.2518');
    V::rate(9.3, '2026-12-26');

    expect(app(NbtRateService::class)->syncUsd())->toMatchArray(['rate' => 9.3, 'created' => false]);
});

it('ошибка сайта, битый ответ или скачок курса: остаётся прошлый курс', function (mixed $response) {
    Http::fake(['nbt.test/*' => $response]);

    $this->artisan('app:sync-nbt-rate')->assertFailed();

    expect(DB::table('currency_rates')->count())->toBe(1);
})->with([
    'http 500' => fn () => Http::response('', 500),
    'не xml' => fn () => Http::response('<html>'),
    'скачок' => fn () => Http::response('<ValCurs><Valute><CharCode>USD</CharCode><Nominal>1</Nominal><Value>92.5</Value></Valute></ValCurs>'),
]);

it('учитывает номинал', function () {
    expect(app(NbtRateService::class)->parse('<ValCurs><Valute><CharCode>UZS</CharCode><Nominal>1000</Nominal><Value>0,78</Value></Valute></ValCurs>', 'UZS'))->toBe(0.00078);
});
