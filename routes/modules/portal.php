<?php

use App\Http\Controllers\Portal\PortalSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * Portal module routes. These run inside the auth and verified middleware.
 */

Route::prefix('customer-portal')->name('portal-settings.')->middleware('can:workspace.manage')
    ->controller(PortalSettingsController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::patch('/', 'update')->middleware('reconfirm')->name('update');
    });
