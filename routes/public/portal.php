<?php

use App\Http\Controllers\Portal\AccountController;
use App\Http\Controllers\Portal\AuthController;
use App\Http\Controllers\Portal\BillingController;
use App\Http\Controllers\Portal\PaymentController;
use App\Http\Controllers\Portal\ProfileController;
use App\Http\Controllers\Portal\TicketController;
use App\Http\Middleware\Portal\RequirePortalSubscriber;
use App\Http\Middleware\Portal\RequirePortalTickets;
use App\Http\Middleware\Portal\ResolvePortal;
use App\Http\Middleware\Portal\ThrottlePortalAttempts;
use Illuminate\Support\Facades\Route;

/*
 * Public portal routes. Resolve the account explicitly and set TenantContext.
 */

$id = '[0-9]{1,18}';

Route::prefix('portal/{slug}')
    ->name('portal.')
    ->where(['slug' => '[A-Za-z0-9_-]{1,63}', 'invoice' => $id, 'payment' => $id, 'ticket' => $id])
    ->group(function () {
        Route::get('/payments/{payment}/status', [PaymentController::class, 'status'])
            ->middleware(['throttle:portal-status', ResolvePortal::class, RequirePortalSubscriber::class])
            ->name('payments.status');

        Route::middleware(['throttle:portal-pages', ResolvePortal::class])->group(function () {
            Route::get('/logo', [AccountController::class, 'logo'])->name('logo');
            Route::get('/login', [AuthController::class, 'show'])->name('login');
            Route::post('/login', [AuthController::class, 'store'])
                ->middleware(ThrottlePortalAttempts::class.':login')
                ->name('login.store');

            Route::middleware(RequirePortalSubscriber::class)->group(function () {
                $limit = fn (string $action) => ThrottlePortalAttempts::class.':'.$action;

                Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
                Route::get('/', [AccountController::class, 'home'])->name('home');
                Route::get('/usage', [AccountController::class, 'usage'])->name('usage');

                Route::get('/renew', [PaymentController::class, 'renew'])->name('renew');
                Route::post('/renew', [PaymentController::class, 'storeRenewal'])->middleware($limit('payment'))->name('renew.store');
                Route::post('/voucher', [PaymentController::class, 'voucher'])->middleware($limit('voucher'))->name('voucher');
                Route::get('/payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');

                Route::get('/billing', [BillingController::class, 'index'])->name('billing');
                Route::get('/invoices/{invoice}', [BillingController::class, 'invoice'])->name('invoices.show');
                Route::get('/invoices/{invoice}/pdf', [BillingController::class, 'invoicePdf'])->middleware($limit('action'))->name('invoices.pdf');
                Route::post('/invoices/{invoice}/pay', [PaymentController::class, 'payInvoice'])->middleware($limit('payment'))->name('invoices.pay');
                Route::get('/receipts/{payment}', [BillingController::class, 'receipt'])->name('receipts.show');
                Route::get('/receipts/{payment}/pdf', [BillingController::class, 'receiptPdf'])->middleware($limit('action'))->name('receipts.pdf');

                Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
                Route::patch('/profile', [ProfileController::class, 'update'])->middleware($limit('action'))->name('profile.update');

                Route::middleware(RequirePortalTickets::class)->prefix('tickets')->name('tickets.')
                    ->controller(TicketController::class)->group(function () use ($limit) {
                        Route::get('/', 'index')->name('index');
                        Route::get('/new', 'create')->name('create');
                        Route::post('/', 'store')->middleware($limit('ticket'))->name('store');
                        Route::get('/{ticket}', 'show')->name('show');
                        Route::post('/{ticket}/reply', 'reply')->middleware($limit('ticket'))->name('reply');
                    });
            });
        });
    });
