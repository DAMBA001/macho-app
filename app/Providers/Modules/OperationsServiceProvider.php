<?php

namespace App\Providers\Modules;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class OperationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app['config'];

        $config->set('filesystems.disks.'.$config->get('operations.expenses.receipts.disk', 'operations'), [
            'driver' => 'local',
            'root' => $config->get('operations.expenses.receipts.root') ?: storage_path('app/operations'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ]);
    }

    public function boot(): void
    {
        RateLimiter::for('operations-write', fn (Request $request) => Limit::perMinute(60)
            ->by('operations-write:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('operations-receipt', fn (Request $request) => Limit::perMinute(60)
            ->by('operations-receipt:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
