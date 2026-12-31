<?php

use App\Http\Controllers\Workspace\WorkspaceSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * Workspace module routes. These run inside the auth and verified middleware.
 */

// Confirm before the form opens so edits and logo uploads are not discarded.
Route::prefix('workspace')->name('workspace.')->middleware(['can:workspace.manage', 'reconfirm'])->group(function () {
    Route::get('/', [WorkspaceSettingsController::class, 'edit'])->name('settings');
    Route::patch('/', [WorkspaceSettingsController::class, 'update'])->name('settings.update');
});
