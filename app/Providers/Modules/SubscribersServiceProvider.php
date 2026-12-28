<?php

namespace App\Providers\Modules;

use App\Contracts\SubscriberService;
use App\Events\PaymentReversed;
use App\Events\SubscriberExpired;
use App\Listeners\Subscribers\RemoveExpiredBinding;
use App\Listeners\Subscribers\ReversePaymentTime;
use App\Services\Subscribers\BindingManager;
use App\Services\Subscribers\SubscriberManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class SubscribersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SubscriberService::class, SubscriberManager::class);
    }

    public function boot(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        if ($handler instanceof Handler) {
            $handler->dontFlash('access_password');
        }

        Event::listen(PaymentReversed::class, [ReversePaymentTime::class, 'reverse']);
        Event::listen(SubscriberExpired::class, [RemoveExpiredBinding::class, 'remove']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('subscribers.bindings.reconcile')) {
                $schedule->call(fn () => $this->app->make(BindingManager::class)->reconcileAll())
                    ->name('subscribers:reconcile-bindings')
                    ->everyMinute()
                    ->withoutOverlapping(10)
                    ->onOneServer();
            }
        });
    }
}
