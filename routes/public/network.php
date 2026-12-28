<?php

use App\Http\Controllers\Network\RouterSetupDownloadController;
use Illuminate\Support\Facades\Route;

/*
 * Public network routes. Resolve the account explicitly and set TenantContext.
 */

Route::get('/router-setup/{token}', RouterSetupDownloadController::class)
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:router-setup')
    ->name('router-setup.download');
