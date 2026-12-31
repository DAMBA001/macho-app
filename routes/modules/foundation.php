<?php

use App\Http\Controllers\Audit\AuditLogController;
use Illuminate\Support\Facades\Route;

/*
 * Foundation module routes. These run inside the auth and verified middleware.
 */

Route::prefix('audit')->name('audit.')->middleware('can:audit.view')->controller(AuditLogController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{entry}', 'show')->where('entry', '[0-9]{1,18}')->name('show');
});
