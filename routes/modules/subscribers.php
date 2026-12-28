<?php

use App\Http\Controllers\Subscribers\SubscriberController;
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
