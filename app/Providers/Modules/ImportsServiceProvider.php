<?php

namespace App\Providers\Modules;

use App\Jobs\Imports\PruneSubscriberImports;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class ImportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind this module's contracts here.
    }

    public function boot(): void
    {
        RateLimiter::for('imports-upload', fn (Request $request) => Limit::perMinute(max(1, (int) config('imports.uploads_per_minute')))
            ->by('imports-upload:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => PruneSubscriberImports::dispatchAll($this->app->make(TenantContext::class)))
                ->name('imports:prune')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();
        });
    }
}
