<?php

use App\Http\Controllers\Developer\ApiTokenController;
use App\Http\Controllers\Developer\DeveloperController;
use App\Http\Controllers\Developer\WebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Developer module routes. These run inside the auth and verified middleware.
 */

Route::prefix('developer')
    ->name('developer.')
    ->middleware('can:developer.manage')
    ->where(['apiToken' => '[0-9]{1,18}', 'webhook' => '[0-9]{1,18}'])
    ->group(function (): void {
        Route::get('/', [DeveloperController::class, 'index'])->name('index');

        Route::prefix('tokens')->name('tokens.')->controller(ApiTokenController::class)->group(function (): void {
            Route::get('/create', 'create')->middleware('reconfirm')->name('create');
            Route::post('/', 'store')->middleware(['reconfirm', 'throttle:developer-write'])->name('store');
            Route::delete('/{apiToken}', 'destroy')->middleware('reconfirm')->name('destroy');
        });

        Route::prefix('webhooks')->name('webhooks.')->controller(WebhookController::class)->group(function (): void {
            Route::get('/create', 'create')->middleware('reconfirm')->name('create');
            Route::post('/', 'store')->middleware(['reconfirm', 'throttle:developer-write'])->name('store');
            Route::get('/{webhook}', 'show')->name('show');
            Route::get('/{webhook}/edit', 'edit')->middleware('reconfirm')->name('edit');
            Route::put('/{webhook}', 'update')->middleware(['reconfirm', 'throttle:developer-write'])->name('update');
            Route::post('/{webhook}/pause', 'pause')->middleware('throttle:developer-write')->name('pause');
            Route::post('/{webhook}/resume', 'resume')->middleware(['reconfirm', 'throttle:developer-write'])->name('resume');
            Route::post('/{webhook}/rotate', 'rotate')->middleware(['reconfirm', 'throttle:developer-write'])->name('rotate');
            Route::post('/{webhook}/test', 'test')->middleware('throttle:developer-test')->name('test');
            Route::delete('/{webhook}', 'destroy')->middleware('reconfirm')->name('destroy');
        });
    });
