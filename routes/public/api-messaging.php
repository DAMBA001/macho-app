<?php

use App\Http\Controllers\Messaging\DeliveryReportController;
use Illuminate\Support\Facades\Route;

/*
 * messaging callback API routes, served under /api.
 */

Route::post('/callbacks/messaging/{callbackKey}', DeliveryReportController::class)
    ->whereUuid('callbackKey')
    ->middleware('throttle:messaging-callbacks')
    ->name('api.messaging.callbacks');
