<?php

use App\Http\Middleware\EnsureActiveSubscription;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', EnsureActiveSubscription::class])->group(function () {
    require __DIR__.'/modules/foundation.php';
    require __DIR__.'/modules/workspace.php';
    require __DIR__.'/modules/staff.php';
    require __DIR__.'/modules/packages.php';
    require __DIR__.'/modules/subscribers.php';
    require __DIR__.'/modules/network.php';
    require __DIR__.'/modules/sessions.php';
    require __DIR__.'/modules/payments.php';
    require __DIR__.'/modules/messaging.php';
    require __DIR__.'/modules/invoicing.php';
    require __DIR__.'/modules/hotspot.php';
    require __DIR__.'/modules/vouchers.php';
    require __DIR__.'/modules/portal.php';
    require __DIR__.'/modules/support.php';
    require __DIR__.'/modules/operations.php';
    require __DIR__.'/modules/reporting.php';
    require __DIR__.'/modules/exchange.php';
    require __DIR__.'/modules/imports.php';
    require __DIR__.'/modules/developer.php';
    require __DIR__.'/modules/onboarding.php';
});

Route::middleware(['auth', 'verified'])->group(function () {
    require __DIR__.'/modules/platform.php';
});

require __DIR__.'/public/hotspot.php';
require __DIR__.'/public/portal.php';
require __DIR__.'/public/network.php';
require __DIR__.'/public/staff.php';
