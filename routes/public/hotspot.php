<?php

use App\Http\Controllers\Hotspot\CaptivePortalController;
use App\Http\Middleware\Hotspot\ResolveCaptivePortal;
use App\Http\Middleware\Hotspot\ThrottleCaptiveAttempts;
use Illuminate\Support\Facades\Route;

/*
 * Public hotspot routes. Resolve the account explicitly and set TenantContext.
 */

Route::prefix('captive/{slug}/{router}')
    ->name('captive.')
    ->where(['slug' => '[A-Za-z0-9_-]{1,63}', 'router' => '[0-9]{1,18}', 'purchase' => '[a-f0-9]{32}', 'access' => '[a-f0-9]{32}'])
    ->controller(CaptivePortalController::class)
    ->group(function () {
        Route::middleware(['throttle:hotspot-pages', ResolveCaptivePortal::class])->group(function () {
            Route::get('/', 'show')->name('show');
            Route::get('/logo', 'logo')->name('logo');
            Route::get('/purchases/{purchase}', 'showPurchase')->name('purchase.show');
            Route::get('/access/{access}', 'showAccess')->name('access');

            Route::post('/purchase', 'purchase')->middleware(ThrottleCaptiveAttempts::class.':purchase')->name('purchase');
            Route::post('/login', 'login')->middleware(ThrottleCaptiveAttempts::class.':login')->name('login');
            Route::post('/voucher', 'voucher')->middleware(ThrottleCaptiveAttempts::class.':voucher')->name('voucher');
        });

        Route::get('/purchases/{purchase}/status', 'purchaseStatus')
            ->middleware(['throttle:hotspot-status', ResolveCaptivePortal::class])
            ->name('purchase.status');
    });
