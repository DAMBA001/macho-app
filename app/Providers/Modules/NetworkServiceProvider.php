<?php

namespace App\Providers\Modules;

use App\Models\MikrotikDevice;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class NetworkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind this module's contracts here.
    }

    public function boot(): void
    {
        // Register this module's listeners, policies and schedules here.
        RateLimiter::for('mikrotik-push', function (Request $request): array {
            $device = (string) $request->route('mikrotikDevice');
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(max(1, (int) config('router_access.push_rate_limits.per_ip', 120)))
                    ->by('mikrotik-push:ip:'.$ip),
                Limit::perMinute(max(1, (int) config('router_access.push_rate_limits.per_device', 20)))
                    ->by('mikrotik-push:device:'.substr($device, 0, 32).':'.$ip),
            ];
        });

        MikrotikDevice::updating(function (MikrotikDevice $device): void {
            if ($device->isDirty(['host', 'ssh_port']) && ! $device->isDirty('ssh_host_key')) {
                $device->ssh_host_key = null;
            }
        });
    }
}
