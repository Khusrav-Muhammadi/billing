<?php

use App\Http\Controllers\Auth\PortalSsoController;
use App\Http\Controllers\Portal\PartnersSsoController;
use App\Http\Controllers\Portal\ProvisioningController;
use Illuminate\Support\Facades\Route;

/*
 * Портал сотрудников (T20), префикс /api. Без общего лимита api (60/мин на IP общий для всех вызовов
 * с сервера): у каждого маршрута свой лимит.
 */

// Back-channel logout (OIDC). Адрес регистрируется в портале как backchannel_logout_uri приложения billing.
Route::post('auth/portal/backchannel-logout', [PortalSsoController::class, 'backchannelLogout'])
    ->middleware('throttle:120,1,portal-backchannel')->name('portal.backchannel');

// Provisioning API: billing — /api/portal/v1, partners (кабинет партнёров, учётки те же) — /api/portal/partners/v1.
foreach (['billing' => 'portal/v1', 'partners' => 'portal/partners/v1'] as $app => $prefix) {
    Route::prefix($prefix)
        ->middleware(['throttle:300,1,portal-service-'.$app, 'portal.service:'.$app])
        ->name('portal.'.$app.'.')
        ->group(function () use ($app) {
            Route::get('roles', [ProvisioningController::class, 'roles'])->defaults('portalApp', $app)->name('roles');
            Route::get('users/{portalUuid}', [ProvisioningController::class, 'show'])->defaults('portalApp', $app)->name('users.show');
            Route::put('users/{portalUuid}', [ProvisioningController::class, 'upsert'])->defaults('portalApp', $app)->name('users.upsert');
            Route::delete('users/{portalUuid}', [ProvisioningController::class, 'destroy'])->defaults('portalApp', $app)->name('users.destroy');
        });
}

// Кабинет партнёров обменивает проверенный id_token портала на токен API биллинга (X-Partners-Token).
Route::post('portal/partners/sso-session', [PartnersSsoController::class, 'store'])
    ->middleware(['partners.token', 'throttle:60,1,portal-partners-sso'])->name('portal.partners.sso');
