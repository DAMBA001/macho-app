<?php

namespace App\Providers\Modules;

use App\Services\Staff\StaffSessions;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class StaffServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel): void {
            $kernel->appendMiddlewareToGroup('web', StaffSessions::class);
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, StaffSessions::class);
        });

        RateLimiter::for('staff-mail', fn (Request $request) => Limit::perMinute(20)
            ->by('staff-mail:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('staff-acceptance', fn (Request $request) => Limit::perMinute(20)
            ->by('staff-acceptance:'.$request->ip()));
    }
}
