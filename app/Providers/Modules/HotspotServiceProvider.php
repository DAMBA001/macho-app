<?php

namespace App\Providers\Modules;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class HotspotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('hotspot-pages', fn (Request $request) => Limit::perMinute(max(1, (int) config('hotspot.limits.pages_per_ip', 300)))
            ->by('hotspot-pages:'.$request->ip()));

        RateLimiter::for('hotspot-status', fn (Request $request) => Limit::perMinute(max(1, (int) config('hotspot.limits.status_per_ip', 1200)))
            ->by('hotspot-status:'.$request->ip()));
    }
}
