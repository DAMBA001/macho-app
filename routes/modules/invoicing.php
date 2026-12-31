<?php

use App\Http\Controllers\Invoicing\InvoiceController;
use App\Http\Controllers\Invoicing\InvoicePaymentController;
use App\Http\Controllers\Invoicing\InvoicingSettingsController;
use App\Http\Controllers\Invoicing\ReceiptController;
use Illuminate\Support\Facades\Route;

/*
 * Invoicing module routes. These run inside the auth and verified middleware.
 */

Route::prefix('invoices')->name('invoices.')->where(['invoice' => '[0-9]{1,18}', 'payment' => '[0-9]{1,18}'])->group(function () {
    Route::middleware(['can:invoices.manage', 'reconfirm'])->controller(InvoicingSettingsController::class)->group(function () {
        Route::get('/settings', 'edit')->name('settings.edit');
        Route::put('/settings', 'update')->name('settings.update');
    });

    Route::controller(InvoiceController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:invoices.view')->name('index');

        Route::middleware('can:invoices.manage')->group(function () {
            Route::get('/create', 'create')->name('create');
            Route::post('/preview', 'preview')->name('preview');
            Route::post('/draft', 'draft')->name('draft');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::post('/renewals', 'renewal')->middleware('throttle:30,1')->name('renewal');
            Route::post('/{invoice}/cancel', 'cancel')->middleware('reconfirm')->name('cancel');
        });

        Route::get('/{invoice}', 'show')->middleware('can:invoices.view')->name('show');
        Route::get('/{invoice}/pdf', 'pdf')->middleware(['can:invoices.view', 'throttle:30,1'])->name('pdf');
    });

    Route::middleware(['can:invoices.view', 'can:payments.create'])->controller(InvoicePaymentController::class)->group(function () {
        Route::post('/{invoice}/payments', 'store')->middleware('throttle:30,1')->name('payments.store');
        Route::post('/{invoice}/payments/{payment}/refresh', 'refresh')->middleware('throttle:20,1')->name('payments.refresh');
    });
});

Route::prefix('receipts')->name('receipts.')->where(['payment' => '[0-9]{1,18}'])
    ->middleware('can:payments.view')->controller(ReceiptController::class)->group(function () {
        Route::get('/{payment}', 'show')->name('show');
        Route::get('/{payment}/pdf', 'pdf')->middleware('throttle:30,1')->name('pdf');
        Route::post('/{payment}/resend', 'resend')->middleware(['can:messages.send', 'throttle:10,1'])->name('resend');
    });
