<?php

use App\Http\Controllers\Platform\WorkspaceController;
use App\Http\Middleware\Platform\EnsurePlatformAdmin;
use Illuminate\Support\Facades\Route;

/*
 * Platform admin routes. These run inside the auth and verified middleware,
 * outside the workspace subscription check.
 */

Route::prefix('platform')->name('platform.')->middleware(EnsurePlatformAdmin::class)
    ->controller(WorkspaceController::class)->group(function () {
        Route::get('/', 'index')->name('index');

        // Confirm before the form opens so the typed reason is not discarded.
        Route::prefix('workspaces/{workspace}')->name('workspaces.')
            ->where(['workspace' => '[0-9]{1,18}'])
            ->middleware('reconfirm')
            ->group(function () {
                Route::get('/suspend', 'confirmSuspend')->name('suspend.confirm');
                Route::post('/suspend', 'suspend')->name('suspend');
                Route::get('/restore', 'confirmRestore')->name('restore.confirm');
                Route::post('/restore', 'restore')->name('restore');
            });
    });
