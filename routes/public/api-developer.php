<?php

use App\Http\Controllers\Developer\ApiController;
use App\Http\Middleware\Developer\AuthenticateApiToken;
use App\Services\Developer\ApiAbilities;
use Illuminate\Support\Facades\Route;

/*
 * developer API routes, served under /api.
 */

Route::prefix('v1')->name('api.v1.')->where(['id' => '[0-9]{1,18}'])->controller(ApiController::class)->group(function (): void {
    $resources = [
        'subscribers' => ['subscriber', ApiAbilities::SUBSCRIBERS],
        'packages' => ['package', ApiAbilities::PACKAGES],
        'payments' => ['payment', ApiAbilities::PAYMENTS],
    ];

    foreach ($resources as $resource => [$single, $ability]) {
        Route::middleware(AuthenticateApiToken::class.':'.$ability)->group(function () use ($resource, $single): void {
            Route::get($resource, $resource)->name("{$resource}.index");
            Route::get("{$resource}/{id}", $single)->name("{$resource}.show");
        });
    }
});
