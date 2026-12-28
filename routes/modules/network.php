<?php

use App\Http\Controllers\Network\RouterConnectionController;
use App\Http\Controllers\Network\RouterController;
use Illuminate\Support\Facades\Route;

/*
 * Network module routes. These run inside the auth and verified middleware.
 */

Route::prefix('routers')->name('routers.')->group(function () {
    Route::get('/', [RouterController::class, 'index'])->middleware('can:routers.view')->name('index');
    Route::post('/', [RouterController::class, 'store'])->middleware(['can:routers.manage', 'reconfirm'])->name('store');

    Route::prefix('{router}')->whereNumber('router')->group(function () {
        Route::get('/', [RouterController::class, 'show'])->middleware('can:routers.view')->name('show');
        Route::patch('/', [RouterController::class, 'update'])->middleware('can:routers.manage')->name('update');
        Route::delete('/', [RouterController::class, 'destroy'])->middleware(['can:routers.manage', 'reconfirm'])->name('destroy');

        Route::post('/setup', [RouterConnectionController::class, 'setup'])->middleware(['can:routers.manage', 'reconfirm'])->name('setup');
        Route::patch('/mode', [RouterConnectionController::class, 'mode'])->middleware(['can:routers.manage', 'reconfirm'])->name('mode');
        Route::post('/check', [RouterConnectionController::class, 'check'])->middleware(['can:routers.operate', 'throttle:20,1'])->name('check');
        Route::post('/services', [RouterConnectionController::class, 'services'])->middleware(['can:routers.manage', 'reconfirm'])->name('services');
        Route::delete('/connection', [RouterConnectionController::class, 'release'])->middleware(['can:routers.manage', 'reconfirm'])->name('release');
    });
});
