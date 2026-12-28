<?php

/*
 * Staff module routes. These run inside the auth and verified middleware.
 */

use App\Http\Controllers\Staff\StaffInvitationController;
use App\Http\Controllers\Staff\StaffMemberController;
use Illuminate\Support\Facades\Route;

Route::prefix('team')->name('team.')->middleware('can:staff.manage')->group(function () {
    Route::get('/members/{member}', [StaffMemberController::class, 'show'])->whereNumber('member')->name('members.show');

    Route::middleware('reconfirm')->group(function () {
        Route::patch('/members/{member}', [StaffMemberController::class, 'update'])->whereNumber('member')->name('members.update');
        Route::patch('/members/{member}/status', [StaffMemberController::class, 'status'])->whereNumber('member')->name('members.status');
        Route::post('/members/{member}/password-reset', [StaffMemberController::class, 'passwordReset'])
            ->whereNumber('member')->middleware('throttle:staff-mail')->name('members.password-reset');

        Route::post('/invitations', [StaffInvitationController::class, 'store'])
            ->middleware('throttle:staff-mail')->name('invitations.store');
        Route::post('/invitations/{invitation}/resend', [StaffInvitationController::class, 'resend'])
            ->whereNumber('invitation')->middleware('throttle:staff-mail')->name('invitations.resend');
        Route::delete('/invitations/{invitation}', [StaffInvitationController::class, 'destroy'])
            ->whereNumber('invitation')->name('invitations.destroy');
    });
});
