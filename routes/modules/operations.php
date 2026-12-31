<?php

use App\Http\Controllers\Operations\EquipmentController;
use App\Http\Controllers\Operations\ExpenseController;
use Illuminate\Support\Facades\Route;

/*
 * Operations module routes. These run inside the auth and verified middleware.
 */

Route::prefix('expenses')->name('expenses.')->where(['expense' => '[0-9]{1,18}'])->controller(ExpenseController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:expenses.view')->name('index');

    Route::middleware('can:expenses.manage')->group(function () {
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:operations-write')->name('store');
        Route::get('/{expense}/edit', 'edit')->name('edit');
        Route::put('/{expense}', 'update')->middleware('throttle:operations-write')->name('update');
        Route::delete('/{expense}', 'destroy')->middleware('reconfirm')->name('destroy');
    });

    Route::get('/{expense}', 'show')->middleware('can:expenses.view')->name('show');
    Route::get('/{expense}/receipt', 'receipt')->middleware(['can:expenses.view', 'throttle:operations-receipt'])->name('receipt');
});

Route::prefix('equipment')->name('equipment.')->where(['equipment' => '[0-9]{1,18}'])->controller(EquipmentController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:equipment.view')->name('index');
    Route::get('/recovery', 'recovery')->middleware('can:equipment.view')->name('recovery');

    Route::middleware('can:equipment.manage')->group(function () {
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:operations-write')->name('store');
        Route::get('/{equipment}/edit', 'edit')->name('edit');
        Route::put('/{equipment}', 'update')->middleware('throttle:operations-write')->name('update');
        Route::post('/{equipment}/assign', 'assign')->middleware('throttle:operations-write')->name('assign');
        Route::post('/{equipment}/return', 'returnToStock')->middleware('throttle:operations-write')->name('return');
        Route::delete('/{equipment}', 'destroy')->middleware('reconfirm')->name('destroy');
    });

    Route::get('/{equipment}', 'show')->middleware('can:equipment.view')->name('show');
});
