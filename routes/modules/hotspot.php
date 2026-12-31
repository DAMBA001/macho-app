<?php

use App\Http\Controllers\Hotspot\HotspotSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * Hotspot module routes. These run inside the auth and verified middleware.
 */

Route::prefix('hotspot')->name('hotspot.')->middleware('can:workspace.manage')
    ->controller(HotspotSettingsController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::patch('/', 'update')->name('update');
        Route::get('/preview', 'preview')->name('preview');
        Route::get('/logo', 'logo')->name('logo');
        Route::get('/routers/{router}/login.html', 'loginPage')
            ->where('router', '[0-9]{1,18}')
            ->name('login-page');
    });
