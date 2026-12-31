<?php

use App\Http\Controllers\Sessions\LiveSessionController;
use Illuminate\Support\Facades\Route;

/*
 * Sessions module routes. These run inside the auth and verified middleware.
 */

Route::prefix('sessions')->name('sessions.')->where(['session' => '[0-9]{1,18}'])->controller(LiveSessionController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:sessions.view')->name('index');
    Route::post('/{session}/disconnect', 'disconnect')->middleware(['can:sessions.manage', 'throttle:30,1'])->name('disconnect');
});
