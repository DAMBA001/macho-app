<?php

/*
 * Public staff routes. Resolve the account explicitly and set TenantContext.
 */

use App\Http\Controllers\Staff\InvitationAcceptanceController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:staff-acceptance')->group(function () {
    Route::get('/staff/invitations/{token}', [InvitationAcceptanceController::class, 'show'])
        ->where('token', '[a-f0-9]{64}')->name('staff.invitations.show');
    Route::post('/staff/invitations/{token}', [InvitationAcceptanceController::class, 'store'])
        ->where('token', '[a-f0-9]{64}')->name('staff.invitations.accept');
});
