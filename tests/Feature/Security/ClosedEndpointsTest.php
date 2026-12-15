<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

/*
 * Открытые эндпоинты из хотфикса T0.2 удалены; токены Sanctum живут 7 дней.
 */

test('open endpoints are no longer registered', function (string $method, string $uri) {
    $registered = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));

    expect($registered)->toBeEmpty();
})->with([
    ['GET', 'api/simple'],
    ['GET', 'api/createInvoice'],
    ['GET', 'api/get/application-data'],
    ['GET', 'api/organization/tariff-info/{organization}'],
    ['POST', 'api/add-organization'],
    ['GET', 'api/tariff-difference'],
    ['POST', 'api/payment'],
    ['POST', 'api/payment/webhook/{provider}'],
    ['POST', 'api/payment/alif/webhook/change-tariff'],
    ['GET', 'api/partners/{country_id}'],
    ['GET', 'blade'],
    ['GET', 'commercial-offer'],
]);

test('removed endpoints are not served', function () {
    // В api есть OPTIONS /{any}, поэтому на чужой метод Laravel может ответить 405, а не 404.
    expect($this->getJson('/api/partners/1')->status())->toBeIn([404, 405])
        ->and($this->getJson('/api/get/application-data')->status())->toBeIn([404, 405])
        ->and($this->postJson('/api/payment/webhook/OCTOBANK', ['status' => 'succeeded'])->status())->toBeIn([404, 405])
        ->and($this->get('/blade')->status())->toBe(404);
});

test('sanctum tokens expire after a week and are pruned', function () {
    expect(config('sanctum.expiration'))->toBe(10080);

    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);
    expect($commands->contains(fn (string $command) => str_contains($command, 'sanctum:prune-expired')))->toBeTrue();
});
