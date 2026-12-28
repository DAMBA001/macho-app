<?php

use App\Http\Controllers\Reporting\AnalyticsController;
use App\Services\Reporting\DashboardFigures;
use Illuminate\Support\Facades\Route;

/*
 * Reporting module routes. These run inside the auth and verified middleware.
 */

Route::prefix('analytics')->name('analytics.')->controller(AnalyticsController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:reports.view')->name('index');
    Route::get('/dashboard', 'dashboard')->middleware(['can:'.DashboardFigures::GATE, 'throttle:reporting-poll'])->name('dashboard');
    Route::put('/daily-sales', 'updateDailySales')
        ->middleware(['can:reports.view', 'can:revenue.view', 'reconfirm', 'throttle:reporting-write'])
        ->name('daily-sales.update');
});
