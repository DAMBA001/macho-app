<?php

namespace App\Providers;

use App\Services\PlanLimitService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class MonitoringServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(Registered::class, function (Registered $event): void {
            $account = $event->user->account ?? null;

            if ($account) {
                app(PlanLimitService::class)->ensureTrial($account);
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('macho:prune-monitoring-data')->dailyAt('01:30')->withoutOverlapping();
        });
    }
}
