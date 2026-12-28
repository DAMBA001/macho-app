<?php

use App\Http\Controllers\Network\RouterAlertController;
use App\Http\Controllers\Network\RouterCompensationController;
use App\Http\Controllers\Network\RouterConnectionController;
use App\Http\Controllers\Network\RouterController;
use App\Http\Controllers\Network\RouterOperationController;
use Illuminate\Support\Facades\Route;

/*
 * Network module routes. These run inside the auth and verified middleware.
 */

Route::prefix('routers')->name('routers.')->group(function () {
    Route::get('/', [RouterController::class, 'index'])->middleware('can:routers.view')->name('index');
    Route::post('/', [RouterController::class, 'store'])->middleware(['can:routers.manage', 'reconfirm'])->name('store');

    Route::get('/alerts', [RouterAlertController::class, 'edit'])->middleware('can:routers.manage')->name('alerts');
    Route::put('/alerts', [RouterAlertController::class, 'update'])->middleware('can:routers.manage')->name('alerts.update');

    Route::prefix('{router}')->whereNumber('router')->group(function () {
        Route::get('/', [RouterController::class, 'show'])->middleware('can:routers.view')->name('show');
        Route::patch('/', [RouterController::class, 'update'])->middleware('can:routers.manage')->name('update');
        Route::delete('/', [RouterController::class, 'destroy'])->middleware(['can:routers.manage', 'reconfirm'])->name('destroy');

        Route::post('/setup', [RouterConnectionController::class, 'setup'])->middleware(['can:routers.manage', 'reconfirm'])->name('setup');
        Route::patch('/mode', [RouterConnectionController::class, 'mode'])->middleware(['can:routers.manage', 'reconfirm'])->name('mode');
        Route::post('/check', [RouterConnectionController::class, 'check'])->middleware(['can:routers.operate', 'throttle:20,1'])->name('check');
        Route::post('/services', [RouterConnectionController::class, 'services'])->middleware(['can:routers.manage', 'reconfirm'])->name('services');
        Route::delete('/connection', [RouterConnectionController::class, 'release'])->middleware(['can:routers.manage', 'reconfirm'])->name('release');

        Route::post('/reboot', [RouterOperationController::class, 'reboot'])->middleware(['can:routers.operate', 'reconfirm', 'throttle:router-operations'])->name('reboot');
        Route::post('/sync-time', [RouterOperationController::class, 'syncTime'])->middleware(['can:routers.operate', 'throttle:router-operations'])->name('sync-time');
        Route::get('/logs', [RouterOperationController::class, 'logs'])->middleware(['can:routers.view', 'throttle:router-operations'])->name('logs');
        Route::post('/backups', [RouterOperationController::class, 'backup'])->middleware(['can:routers.manage', 'throttle:router-operations'])->name('backups.store');
        Route::get('/backups/{backup}', [RouterOperationController::class, 'download'])->whereNumber('backup')->middleware(['can:routers.manage', 'reconfirm:routers.show'])->name('backups.download');

        Route::prefix('compensation')->name('compensation.')->middleware(['can:routers.view', 'can:subscribers.change_expiry'])->group(function () {
            Route::get('/', [RouterCompensationController::class, 'create'])->name('create');
            Route::post('/preview', [RouterCompensationController::class, 'preview'])->name('preview');
            Route::get('/preview/{token}', [RouterCompensationController::class, 'review'])->whereAlphaNumeric('token')->name('review');
            Route::post('/preview/{token}', [RouterCompensationController::class, 'apply'])->whereAlphaNumeric('token')->middleware('reconfirm')->name('apply');
            Route::get('/{run}', [RouterCompensationController::class, 'show'])->whereNumber('run')->name('show');
        });
    });
});
