<?php

use App\Http\Controllers\API\TrainingDemoController;
use Illuminate\Support\Facades\Route;

/*
 * Онбординг -> биллинг: учебное демо кандидата. Кто кандидат и что ему можно, проверяет онбординг.
 * Лимиты по кандидату — в TrainingDemoService: все запросы приходят с одного IP.
 */
Route::prefix('training/candidates/{candidate}/demo')
    ->whereNumber('candidate')
    ->middleware(['training.token', 'throttle:300,1'])
    ->controller(TrainingDemoController::class)
    ->group(function () {
        Route::get('/', 'show');
        Route::post('/', 'store');
        Route::post('link', 'link');
        Route::post('confirm', 'confirm');
        Route::post('login', 'login');
        Route::post('facts', 'facts');
        Route::post('close', 'close');
    });
