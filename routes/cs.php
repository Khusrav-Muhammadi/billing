<?php

use App\Http\Controllers\Cs\CsController;
use Illuminate\Support\Facades\Route;

/*
 * Служебный API Customer Success: /api/cs/v1 (middleware throttle:cs-api, cs.token).
 * Подключается в RouteServiceProvider.
 */
Route::get('clients', [CsController::class, 'clients']);
Route::get('clients/{id}/subscription', [CsController::class, 'subscription'])->whereNumber('id');
Route::get('clients/{id}/health', [CsController::class, 'health'])->whereNumber('id');
Route::post('clients/{id}/renewal-invoices', [CsController::class, 'createRenewalInvoice'])->whereNumber('id');
Route::get('clients/{id}/services', [CsController::class, 'clientServices'])->whereNumber('id');
Route::get('clients/{id}/extra-users', [CsController::class, 'extraUsers'])->whereNumber('id');
Route::post('clients/{id}/service-connections', [CsController::class, 'createServiceConnection'])->whereNumber('id');
Route::get('service-connections/{id}', [CsController::class, 'serviceConnection'])->whereNumber('id');
Route::get('services', [CsController::class, 'services']);
Route::get('health/latest', [CsController::class, 'healthLatest']);
// Те же данные, что страницы /client-health и /client-activity (ClientHealthReadService).
Route::get('health/clients', [CsController::class, 'healthClients']);
Route::get('health/snapshots', [CsController::class, 'healthSnapshots']);
Route::get('clients/{id}/health/history', [CsController::class, 'healthHistory'])->whereNumber('id');
Route::get('activity', [CsController::class, 'activity']);
Route::get('invoices/{id}', [CsController::class, 'invoice'])->whereNumber('id');
Route::get('invoices/{id}/pdf', [CsController::class, 'invoicePdf'])->whereNumber('id');
Route::get('partners', [CsController::class, 'partners']);
