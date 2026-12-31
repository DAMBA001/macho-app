<?php

use App\Http\Controllers\Radius\RadiusBridgeController;
use App\Http\Middleware\Radius\AuthenticateRadiusBridge;
use Illuminate\Support\Facades\Route;

/*
 * network API routes, served under /api.
 */

Route::prefix('radius')
    ->name('api.radius.')
    ->middleware(AuthenticateRadiusBridge::class)
    ->controller(RadiusBridgeController::class)
    ->group(function (): void {
        Route::post('client', 'client')->name('client');
        Route::post('authorize', 'authorize')->name('authorize');
        Route::post('accounting', 'accounting')->name('accounting');
    });
