<?php

use App\Enums\Permission;
use App\Http\Controllers\Packages\PackageController;
use Illuminate\Support\Facades\Route;

/*
 * Packages module routes. These run inside the auth and verified middleware.
 */

Route::prefix('packages')->name('packages.')->group(function () {
    Route::middleware('can:'.Permission::PackagesView->value)->group(function () {
        Route::get('/', [PackageController::class, 'index'])->name('index');
        Route::get('/archived', [PackageController::class, 'archived'])->name('archived');
    });

    Route::middleware('can:'.Permission::PackagesManage->value)->group(function () {
        Route::get('/create', [PackageController::class, 'create'])->name('create');
        Route::post('/', [PackageController::class, 'store'])->name('store');

        Route::whereNumber('package')->group(function () {
            Route::get('/{package}/edit', [PackageController::class, 'edit'])->name('edit');
            Route::patch('/{package}', [PackageController::class, 'update'])->name('update');
            Route::patch('/{package}/status', [PackageController::class, 'status'])->name('status');
            Route::post('/{package}/move', [PackageController::class, 'move'])->name('move');
            Route::get('/{package}/archive', [PackageController::class, 'confirmArchive'])->name('archive');
            Route::delete('/{package}', [PackageController::class, 'destroy'])->middleware('reconfirm')->name('destroy');
            Route::post('/{package}/restore', [PackageController::class, 'restore'])->withTrashed()->name('restore');
        });
    });
});
