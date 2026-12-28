<?php

use App\Http\Controllers\Exchange\ExportController;
use App\Http\Controllers\Exchange\SearchController;
use Illuminate\Support\Facades\Route;

/*
 * Exchange module routes. These run inside the auth and verified middleware.
 */

/* Open to signed-in staff. Each result group checks its own view permission. */
Route::get('/search', [SearchController::class, 'index'])
    ->middleware('throttle:exchange-search')
    ->name('search.index');

Route::prefix('exports')->name('exports.')->controller(ExportController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:reports.view')->name('index');

    Route::get('/subscribers', 'subscribers')
        ->middleware(['can:subscribers.export', 'reconfirm', 'throttle:exchange-exports'])
        ->name('subscribers');

    Route::get('/payments', 'payments')
        ->middleware(['can:payments.export', 'reconfirm', 'throttle:exchange-exports'])
        ->name('payments');

    Route::get('/sessions', 'sessions')
        ->middleware(['can:sessions.view', 'can:reports.view', 'reconfirm', 'throttle:exchange-exports'])
        ->name('sessions');
});
