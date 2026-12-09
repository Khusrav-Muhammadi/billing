<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PortalSsoController;
use App\Http\Controllers\Auth\RegisteredUserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('register', [RegisteredUserController::class, 'create'])
                ->name('register');

    Route::post('register', [RegisteredUserController::class, 'store']);

    Route::get('login', [AuthenticatedSessionController::class, 'create'])
                ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store'])->name('auth.login');

    // Вход сотрудников через портал (OIDC). Выключен (PORTAL_SSO_ENABLED=false) — 404.
    // Уже вошедшего guest отправит на /dashboard: плитка портала ведёт сюда.
    Route::middleware('throttle:30,1,portal-sso')->group(function () {
        Route::get('auth/portal/redirect', [PortalSsoController::class, 'redirect'])->name('portal.redirect');
        Route::get('auth/portal/callback', [PortalSsoController::class, 'callback'])->name('portal.callback');
    });

});

Route::middleware('auth')->group(function () {
    Route::get('logout', [AuthenticatedSessionController::class, 'destroy'])
                ->name('logout');
});
