<?php

use App\Http\Controllers\MikrotikPushSnapshotController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/mikrotik/{mikrotikDevice}/snapshots', [MikrotikPushSnapshotController::class, 'store'])
    ->middleware('throttle:mikrotik-push')
    ->name('api.mikrotik.snapshots.store');

require __DIR__.'/public/api-callbacks.php';
require __DIR__.'/public/api-messaging.php';
require __DIR__.'/public/api-developer.php';
require __DIR__.'/public/api-network.php';
