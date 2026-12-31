<?php

namespace App\Providers\Modules;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class ExchangeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind this module's contracts here.
    }

    public function boot(): void
    {
        foreach (['search', 'exports'] as $group) {
            RateLimiter::for('exchange-'.$group, fn (Request $request) => Limit::perMinute(max(1, (int) config("exchange.{$group}.per_minute")))
                ->by("exchange-{$group}:".($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }
    }
}
