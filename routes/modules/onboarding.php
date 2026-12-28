<?php

use App\Http\Controllers\Onboarding\GettingStartedController;
use Illuminate\Support\Facades\Route;

/*
 * Onboarding module routes. These run inside the auth and verified middleware.
 */

Route::get('/getting-started', [GettingStartedController::class, 'index'])
    ->middleware('can:workspace.manage')
    ->name('getting-started.index');
