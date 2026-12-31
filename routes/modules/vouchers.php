<?php

use App\Http\Controllers\Vouchers\VoucherBatchController;
use App\Http\Controllers\Vouchers\VoucherController;
use Illuminate\Support\Facades\Route;

/*
 * Vouchers module routes. These run inside the auth and verified middleware.
 */

Route::prefix('vouchers')->name('vouchers.')
    ->where(['batch' => '[0-9]{1,18}', 'voucher' => '[0-9]{1,18}', 'message' => '[0-9]{1,18}'])
    ->middleware('cache.headers:no_store;private')
    ->group(function () {
        Route::middleware('can:vouchers.view')->group(function () {
            Route::get('/', [VoucherBatchController::class, 'index'])->name('index');
            Route::get('/batches/{batch}', [VoucherBatchController::class, 'show'])->name('batches.show');
            Route::get('/codes', [VoucherController::class, 'index'])->name('codes');
            Route::get('/{voucher}', [VoucherController::class, 'show'])->name('show');
        });

        Route::middleware('can:vouchers.manage')->group(function () {
            Route::get('/create', [VoucherBatchController::class, 'create'])->name('create');
            Route::post('/', [VoucherBatchController::class, 'store'])->middleware('throttle:vouchers-generate')->name('store');
            Route::get('/batches/{batch}/print', [VoucherBatchController::class, 'print'])->name('batches.print');
            Route::delete('/batches/{batch}', [VoucherBatchController::class, 'destroy'])->middleware('reconfirm')->name('batches.destroy');

            Route::post('/lookup', [VoucherController::class, 'lookup'])->middleware('throttle:vouchers-lookup')->name('lookup');
            Route::delete('/{voucher}', [VoucherController::class, 'destroy'])->middleware('reconfirm')->name('destroy');

            Route::middleware(['can:messages.send', 'throttle:vouchers-sms'])->group(function () {
                Route::post('/{voucher}/sms', [VoucherController::class, 'send'])->name('sms.send');
                Route::post('/{voucher}/sms/{message}/resend', [VoucherController::class, 'resend'])->name('sms.resend');
            });
        });
    });
