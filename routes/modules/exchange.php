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

    $exports = [
        'subscribers' => ['can:subscribers.export'],
        'payments' => ['can:payments.export'],
        'sessions' => ['can:sessions.view', 'can:reports.view'],
    ];

    foreach ($exports as $export => $permissions) {
        Route::get("/{$export}", $export)
            ->middleware([...$permissions, "reconfirm:exports.{$export}.ready", 'throttle:exchange-exports'])
            ->name($export);

        Route::get("/{$export}/ready", 'ready')
            ->middleware([...$permissions, 'reconfirm'])
            ->name("{$export}.ready");
    }
});
