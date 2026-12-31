<?php

namespace App\Providers\Modules;

use App\Contracts\AccessAuthorizer;
use App\Contracts\SessionAccounting;
use App\Jobs\Radius\CloseStaleSessions;
use App\Services\Radius\RadiusAccessAuthorizer;
use App\Services\Radius\RadiusSessionAccounting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class RadiusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccessAuthorizer::class, RadiusAccessAuthorizer::class);
        $this->app->bind(SessionAccounting::class, RadiusSessionAccounting::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('radius.stale.enabled', true)) {
                $schedule->job(new CloseStaleSessions)
                    ->name('radius:close-stale-sessions')
                    ->everyMinute()
                    ->withoutOverlapping(10)
                    ->onOneServer();
            }
        });
    }
}
