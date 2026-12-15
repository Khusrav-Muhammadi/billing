<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * PATCH /api/profile/{user}: только свой профиль (раньше токеном партнёра меняли почту админа).
 */

test('partner token cannot change another user profile', function () {
    $admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@example.com']);
    $partner = User::factory()->create(['role' => 'partner']);

    Sanctum::actingAs($partner);

    $this->patchJson("/api/profile/{$admin->id}", [
        'name' => 'Hacked',
        'email' => 'attacker@example.com',
    ])->assertForbidden();

    $admin->refresh();
    expect($admin->email)->toBe('admin@example.com')
        ->and($admin->name)->not->toBe('Hacked');
});

test('partner can update own profile without changing email', function () {
    $partner = User::factory()->create(['role' => 'partner']);

    Sanctum::actingAs($partner);

    $this->patchJson("/api/profile/{$partner->id}", [
        'name' => 'New Name',
        'email' => $partner->email,
        'phone' => '998901234567',
    ])->assertOk()->assertJson(['result' => true]);

    expect($partner->fresh()->name)->toBe('New Name');
});

test('wrong current password blocks email change', function () {
    $partner = User::factory()->create(['role' => 'partner', 'email' => 'old@example.com']);

    Sanctum::actingAs($partner);

    $this->patchJson("/api/profile/{$partner->id}", [
        'name' => $partner->name,
        'email' => 'new@example.com',
        'current_password' => 'wrong-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect($partner->fresh()->email)->toBe('old@example.com');
});

test('correct current password allows email change', function () {
    $partner = User::factory()->create(['role' => 'partner', 'email' => 'old@example.com']);

    Sanctum::actingAs($partner);

    $this->patchJson("/api/profile/{$partner->id}", [
        'name' => $partner->name,
        'email' => 'new@example.com',
        'current_password' => 'password',
    ])->assertOk();

    expect($partner->fresh()->email)->toBe('new@example.com');
});

test('current password is required for email change when the flag is on', function () {
    config(['auth.profile_email_change_requires_password' => true]);
    $partner = User::factory()->create(['role' => 'partner', 'email' => 'old@example.com']);

    Sanctum::actingAs($partner);

    $this->patchJson("/api/profile/{$partner->id}", [
        'name' => $partner->name,
        'email' => 'new@example.com',
    ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect($partner->fresh()->email)->toBe('old@example.com');
});
