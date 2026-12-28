<?php

use App\Http\Controllers\Support\LeadController;
use App\Http\Controllers\Support\TicketController;
use Illuminate\Support\Facades\Route;

/*
 * Support module routes. These run inside the auth and verified middleware.
 */

Route::prefix('tickets')->name('tickets.')->where(['ticket' => '[0-9]{1,18}'])->controller(TicketController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:tickets.view')->name('index');

    Route::middleware('can:tickets.manage')->group(function () {
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
        Route::put('/{ticket}', 'update')->name('update');
        Route::post('/{ticket}/comments', 'comment')->middleware('throttle:60,1')->name('comments.store');
    });

    Route::get('/{ticket}', 'show')->middleware('can:tickets.view')->name('show');
});

Route::prefix('leads')->name('leads.')->where(['lead' => '[0-9]{1,18}'])->controller(LeadController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:leads.view')->name('index');

    Route::middleware('can:leads.manage')->group(function () {
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
        Route::get('/{lead}/edit', 'edit')->name('edit');
        Route::put('/{lead}', 'update')->name('update');
        Route::post('/{lead}/convert', 'convert')->middleware(['can:subscribers.create', 'throttle:30,1'])->name('convert');
        Route::post('/{lead}/link', 'link')->middleware(['can:subscribers.view', 'throttle:30,1'])->name('link');
    });

    Route::get('/{lead}', 'show')->middleware('can:leads.view')->name('show');
});
