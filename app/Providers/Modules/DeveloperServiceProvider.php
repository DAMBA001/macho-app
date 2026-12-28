<?php

namespace App\Providers\Modules;

use App\Events\PaymentConfirmed;
use App\Events\PaymentReversed;
use App\Events\SubscriberCreated;
use App\Events\SubscriberExpired;
use App\Events\SubscriberRenewed;
use App\Jobs\Developer\PruneWebhookDeliveries;
use App\Listeners\Developer\QueueWebhooks;
use App\Services\Developer\ApiErrors;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Throwable;

class DeveloperServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Listener methods have their own names so event discovery does not add them twice.
        Event::listen(PaymentConfirmed::class, [QueueWebhooks::class, 'paymentConfirmed']);
        Event::listen(PaymentReversed::class, [QueueWebhooks::class, 'paymentReversed']);
        Event::listen(SubscriberCreated::class, [QueueWebhooks::class, 'subscriberCreated']);
        Event::listen(SubscriberRenewed::class, [QueueWebhooks::class, 'subscriberRenewed']);
        Event::listen(SubscriberExpired::class, [QueueWebhooks::class, 'subscriberExpired']);

        $handler = $this->app->make(ExceptionHandler::class);

        if ($handler instanceof Handler) {
            $handler->renderable(fn (Throwable $exception, Request $request) => ApiErrors::render($exception, $request));
        }

        RateLimiter::for('developer-write', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('developer-write:'.$request->user()?->getAuthIdentifier()));

        RateLimiter::for('developer-test', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('developer.webhooks.test_sends_per_minute'))
        )->by('developer-test:'.$request->user()?->getAttribute('account_id')));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => PruneWebhookDeliveries::dispatchAll($this->app->make(TenantContext::class)))
                ->name('developer:prune-webhook-deliveries')
                ->dailyAt('03:40')
                ->withoutOverlapping(30)
                ->onOneServer();
        });
    }
}
