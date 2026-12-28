<?php

use App\Http\Controllers\Messaging\ComposeController;
use App\Http\Controllers\Messaging\MessageController;
use App\Http\Controllers\Messaging\MessageTemplateController;
use App\Http\Controllers\Messaging\SmsProviderController;
use Illuminate\Support\Facades\Route;

/*
 * Messaging module routes. These run inside the auth and verified middleware.
 */

Route::prefix('messages')->name('messages.')->group(function () {
    Route::get('/', [MessageController::class, 'index'])->middleware('can:messages.view')->name('index');

    Route::prefix('compose')->middleware(['can:messages.send', 'can:subscribers.view'])
        ->controller(ComposeController::class)->group(function () {
            Route::get('/', 'create')->name('compose');
            Route::get('/subscribers', 'subscribers')->name('compose.subscribers');
            Route::post('/review', 'review')->name('compose.review');

            Route::prefix('review/{draft}')->whereUuid('draft')->name('compose.')->group(function () {
                Route::get('/', 'confirm')->name('confirm');
                Route::post('/', 'send')->middleware('throttle:messaging-compose')->name('send');
                Route::post('/credentials', 'credentials')
                    ->middleware(['can:subscribers.view_credentials', 'reconfirm', 'throttle:messaging-compose'])
                    ->name('credentials');
            });
        });

    Route::get('/templates', [MessageTemplateController::class, 'index'])->middleware('can:messages.view')->name('templates.index');
    Route::put('/templates/{event}', [MessageTemplateController::class, 'update'])
        ->where('event', '[a-z_]+')
        ->middleware('can:messages.send')
        ->name('templates.update');
    Route::put('/reminders', [MessageTemplateController::class, 'reminders'])->middleware('can:messages.send')->name('reminders.update');

    // Confirm before the form opens so typed credentials are not discarded.
    Route::prefix('provider')->name('provider.')->middleware(['can:integrations.manage', 'reconfirm'])
        ->controller(SmsProviderController::class)->group(function () {
            Route::get('/', 'edit')->name('edit');
            Route::put('/', 'update')->name('update');
            Route::post('/test', 'test')->middleware(['can:messages.send', 'throttle:messaging-test'])->name('test');
        });

    Route::get('/{message}', [MessageController::class, 'show'])
        ->where('message', '[0-9]{1,18}')
        ->middleware('can:messages.view')
        ->name('show');
});
