<?php

namespace App\Providers\Modules;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class PortalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('portal-pages', fn (Request $request) => Limit::perMinute(max(1, (int) config('portal.limits.pages_per_ip', 300)))
            ->by('portal-pages:'.$request->ip()));

        RateLimiter::for('portal-status', fn (Request $request) => Limit::perMinute(max(1, (int) config('portal.limits.status_per_ip', 1200)))
            ->by('portal-status:'.$request->ip()));
    }
}
