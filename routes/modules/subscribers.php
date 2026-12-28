<?php

use App\Http\Controllers\Subscribers\SubscriberBillingController;
use App\Http\Controllers\Subscribers\SubscriberController;
use App\Http\Controllers\Subscribers\SubscriberLifecycleController;
use Illuminate\Support\Facades\Route;

/*
 * Subscribers module routes. These run inside the auth and verified middleware.
 */

Route::prefix('subscribers')->name('subscribers.')->where(['subscriber' => '[0-9]{1,18}'])->controller(SubscriberController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:subscribers.view')->name('index');
    Route::get('/create', 'create')->middleware('can:subscribers.create')->name('create');
    Route::post('/', 'store')->middleware('can:subscribers.create')->name('store');
    Route::get('/{subscriber}', 'show')->middleware('can:subscribers.view')->name('show');
    Route::get('/{subscriber}/edit', 'edit')->middleware('can:subscribers.update')->name('edit');
    Route::put('/{subscriber}', 'update')->middleware('can:subscribers.update')->name('update');
    Route::post('/{subscriber}/expiry', 'changeExpiry')
        ->middleware(['can:subscribers.change_expiry', 'reconfirm'])
        ->name('expiry');
});

Route::prefix('subscribers/{subscriber}')->name('subscribers.')->where(['subscriber' => '[0-9]{1,18}'])->controller(SubscriberLifecycleController::class)->group(function () {
    Route::middleware('can:subscribers.update')->group(function () {
        Route::post('/pause', 'pause')->name('pause');
        Route::post('/resume', 'resume')->name('resume');
        Route::post('/block', 'block')->name('block');
        Route::post('/unblock', 'unblock')->name('unblock');
        Route::post('/binding', 'syncBinding')->name('binding');
    });

    Route::post('/compensate', 'compensate')
        ->middleware(['can:subscribers.change_expiry', 'reconfirm'])
        ->name('compensate');
    Route::delete('/', 'destroy')
        ->middleware(['can:subscribers.delete', 'reconfirm'])
        ->name('destroy');
});

Route::prefix('subscribers/{subscriber}')->name('subscribers.')->where(['subscriber' => '[0-9]{1,18}'])->controller(SubscriberBillingController::class)->group(function () {
    Route::middleware(['can:subscribers.update', 'can:invoices.manage', 'reconfirm'])->group(function () {
        Route::put('/discount', 'discount')->name('discount');
        Route::delete('/discount', 'removeDiscount')->name('discount.remove');
    });

    Route::get('/statement', 'statement')
        ->middleware(['can:subscribers.view', 'can:payments.view'])
        ->name('statement');
});
