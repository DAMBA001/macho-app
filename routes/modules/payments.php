<?php

use App\Http\Controllers\Payments\GatewaySettingsController;
use App\Http\Controllers\Payments\PaymentController;
use Illuminate\Support\Facades\Route;

/*
 * Payments module routes. These run inside the auth and verified middleware.
 */

Route::prefix('payments')->name('payments.')->where(['payment' => '[0-9]{1,18}'])->group(function () {
    Route::middleware(['can:integrations.manage', 'reconfirm'])->controller(GatewaySettingsController::class)->group(function () {
        Route::get('/gateway', 'edit')->name('gateway.edit');
        Route::put('/gateway', 'update')->name('gateway.update');
    });

    Route::controller(PaymentController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:payments.view')->name('index');
        Route::get('/create', 'create')->middleware('can:payments.create')->name('create');
        Route::post('/', 'store')->middleware(['can:payments.create', 'throttle:30,1'])->name('store');
        Route::get('/{payment}', 'show')->middleware('can:payments.view')->name('show');
        Route::post('/{payment}/refresh', 'refresh')->middleware(['can:payments.create', 'throttle:20,1'])->name('refresh');
        Route::post('/{payment}/reverse', 'reverse')->middleware(['can:payments.reverse', 'reconfirm'])->name('reverse');
    });
});
