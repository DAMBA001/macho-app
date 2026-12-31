<?php

namespace App\Providers\Modules;

use App\Contracts\SessionController;
use App\Events\SubscriberAccessChanged;
use App\Jobs\Sessions\ExpireSubscribers;
use App\Jobs\Sessions\ResumePausedSubscribers;
use App\Listeners\Sessions\DisconnectOnAccessChange;
use App\Services\Sessions\DisconnectTransport;
use App\Services\Sessions\FakeDisconnectTransport;
use App\Services\Sessions\RadiusSessionController;
use App\Services\Sessions\SessionDisconnectException;
use App\Services\Sessions\UdpDisconnectTransport;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class SessionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DisconnectTransport::class, function ($app): DisconnectTransport {
            return match (config('sessions.disconnect.driver')) {
                'udp' => $app->make(UdpDisconnectTransport::class),
                'fake' => $app->isProduction()
                    ? throw new SessionDisconnectException('The fake disconnect driver cannot be used in production.')
                    : $app->make(FakeDisconnectTransport::class),
                default => throw new SessionDisconnectException('The disconnect driver is not supported.'),
            };
        });

        $this->app->bind(SessionController::class, RadiusSessionController::class);
    }

    public function boot(): void
    {
        Event::listen(SubscriberAccessChanged::class, [DisconnectOnAccessChange::class, 'onAccessChanged']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('sessions.resume.enabled')) {
                $schedule->call(fn () => ResumePausedSubscribers::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('sessions:resume-paused-subscribers')->everyMinute()->withoutOverlapping(10)->onOneServer();
            }

            if (config('sessions.expiry.enabled')) {
                $schedule->call(fn () => ExpireSubscribers::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('sessions:expire-subscribers')->everyMinute()->withoutOverlapping(10)->onOneServer();
            }
        });
    }
}
