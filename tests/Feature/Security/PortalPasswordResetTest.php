<?php

use App\Jobs\SendPortalPasswordResetCodeJob;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

/*
 * «Забыли пароль» портала партнёров не обслуживает админов: ответ как для несуществующего логина.
 */

beforeEach(function () {
    config(['partners_portal.token' => 'test-portal-token']);
    Bus::fake();
});

function portalForgot($test, string $login)
{
    return $test->postJson('/api/partner-program/password/forgot', ['login' => $login], [
        'X-Partners-Token' => 'test-portal-token',
    ]);
}

test('admin gets the same answer as an unknown login and no code is sent', function () {
    User::factory()->create(['role' => 'admin', 'email' => 'admin@example.com', 'login' => 'boss']);

    $unknown = portalForgot($this, 'nobody@example.com')->assertOk()->json();
    $byEmail = portalForgot($this, 'admin@example.com')->assertOk()->json();
    $byLogin = portalForgot($this, 'boss')->assertOk()->json();

    expect($byEmail)->toBe($unknown)
        ->and($byLogin)->toBe($unknown)
        ->and($byEmail['email_hint'])->toBeNull();

    Bus::assertNotDispatched(SendPortalPasswordResetCodeJob::class);
});

test('admin password cannot be reset through the portal', function () {
    $admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@example.com']);
    $hash = $admin->password;

    portalForgot($this, 'admin@example.com')->assertOk();

    $this->postJson('/api/partner-program/password/reset', [
        'login' => 'admin@example.com',
        'code' => '123456',
        'password' => 'new-password-123',
    ], ['X-Partners-Token' => 'test-portal-token'])->assertUnprocessable();

    expect($admin->fresh()->password)->toBe($hash);
});

test('partner still receives a reset code', function () {
    User::factory()->create(['role' => 'partner', 'email' => 'partner@example.com']);

    $response = portalForgot($this, 'partner@example.com')->assertOk();

    expect($response->json('email_hint'))->not->toBeNull();
    Bus::assertDispatched(SendPortalPasswordResetCodeJob::class);
});
