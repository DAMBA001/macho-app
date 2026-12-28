<?php

use App\Http\Controllers\Imports\ImportController;
use Illuminate\Support\Facades\Route;

/*
 * Imports module routes. These run inside the auth and verified middleware.
 */

Route::prefix('imports')->name('imports.')->middleware('can:subscribers.import')
    ->where(['import' => '[0-9]{1,18}'])
    ->controller(ImportController::class)
    ->group(function () {
        Route::get('/', 'create')->name('create');
        Route::get('/template', 'template')->name('template');
        Route::post('/', 'store')->middleware('throttle:imports-upload')->name('store');
        Route::get('/{import}', 'show')->name('show');
        Route::get('/{import}/progress', 'progress')->name('progress');
        Route::post('/{import}/confirm', 'confirm')->middleware('reconfirm')->name('confirm');
        Route::delete('/{import}', 'destroy')->name('destroy');
    });
