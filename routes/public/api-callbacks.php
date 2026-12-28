<?php

use App\Http\Controllers\Payments\PaymentCallbackController;
use Illuminate\Support\Facades\Route;

/*
 * callbacks API routes, served under /api.
 */

Route::post('/callbacks/payments/{callbackKey}', PaymentCallbackController::class)
    ->middleware('throttle:payment-callbacks')
    ->name('api.callbacks.payments');
