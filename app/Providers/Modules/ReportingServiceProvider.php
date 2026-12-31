<?php

namespace App\Providers\Modules;

use App\Jobs\Reporting\SendDailySalesReport;
use App\Models\User;
use App\Services\Reporting\DashboardComposer;
use App\Services\Reporting\DashboardFigures;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class ReportingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::define(DashboardFigures::GATE, fn (User $user): bool => DashboardFigures::visibleTo($user));

        View::composer('reporting.partials.dashboard', DashboardComposer::class);

        foreach (['reporting-poll' => 30, 'reporting-write' => 20] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)
                ->by($name.':'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('reporting.daily_sales.enabled')) {
                $schedule->call(fn () => SendDailySalesReport::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('reporting:daily-sales')->everyFifteenMinutes()->withoutOverlapping(10)->onOneServer();
            }
        });
    }
}
