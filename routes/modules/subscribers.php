<?php

use App\Http\Controllers\Subscribers\SubscriberBillingController;
use App\Http\Controllers\Subscribers\SubscriberBulkController;
use App\Http\Controllers\Subscribers\SubscriberController;
use App\Http\Controllers\Subscribers\SubscriberLifecycleController;
use App\Http\Controllers\Subscribers\SubscriberNoteController;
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

Route::post('subscribers/{subscriber}/notes', [SubscriberNoteController::class, 'store'])
    ->where(['subscriber' => '[0-9]{1,18}'])
    ->middleware(['can:subscribers.view', 'can:subscribers.update'])
    ->name('subscribers.notes.store');

Route::prefix('subscribers/bulk')->name('subscribers.bulk.')->middleware('can:subscribers.view')->controller(SubscriberBulkController::class)->group(function () {
    Route::post('/message', 'message')->middleware('can:messages.send')->name('message');

    Route::prefix('compensation')->name('compensation.')->middleware('can:subscribers.change_expiry')->group(function () {
        Route::post('/', 'start')->name('start');

        Route::prefix('{run}')->whereUuid('run')->group(function () {
            Route::get('/', 'edit')->name('edit');
            Route::post('/', 'preview')->name('preview');
            Route::get('/review', 'review')->name('review');
            Route::post('/review', 'apply')->middleware('reconfirm')->name('apply');
        });
    });
});
