<?php

namespace App\Providers\Modules;

use App\Contracts\RouterClient;
use App\Contracts\RouterProvisioner;
use App\Events\RouterCameOnline;
use App\Events\RouterWentOffline;
use App\Jobs\Network\CheckRouterConnection;
use App\Listeners\Network\RecordRouterStatus;
use App\Models\MikrotikDevice;
use App\Models\RouterBackup;
use App\Services\Network\ApiRouterClient;
use App\Services\Network\CommandTunnelPeerManager;
use App\Services\Network\FakeRouterClient;
use App\Services\Network\FakeTunnelPeerManager;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterBackups;
use App\Services\Network\RouterStatusHistory;
use App\Services\Network\TunnelPeerManager;
use App\Services\Network\WireGuardRouterProvisioner;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class NetworkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TunnelPeerManager::class, fn ($app) => match (config('network.wireguard.driver')) {
            'command' => $app->make(CommandTunnelPeerManager::class),
            'fake' => $this->fake($app->make(FakeTunnelPeerManager::class)),
            default => throw new NetworkException('The WireGuard driver is not supported.'),
        });

        $this->app->singleton(RouterClient::class, fn ($app) => match (config('network.client.driver')) {
            'api' => $app->make(ApiRouterClient::class),
            'fake' => $this->fake($app->make(FakeRouterClient::class)),
            default => throw new NetworkException('The router client driver is not supported.'),
        });

        $this->app->bind(RouterProvisioner::class, WireGuardRouterProvisioner::class);
    }

    public function boot(): void
    {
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

        RateLimiter::for('router-setup', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('network.setup.rate_limit_per_minute', 10))
        )->by('router-setup:'.$request->ip()));

        RateLimiter::for('router-operations', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('router-operations:'.$request->route()?->getName().':'.$request->user()?->getAuthIdentifier()));

        Event::listen(RouterWentOffline::class, [RecordRouterStatus::class, 'offline']);
        Event::listen(RouterCameOnline::class, [RecordRouterStatus::class, 'online']);

        MikrotikDevice::deleting(function (MikrotikDevice $device): void {
            $backups = app(TenantContext::class)->runAs((int) $device->account_id, fn () => RouterBackup::query()
                ->where('mikrotik_device_id', $device->id)
                ->get());

            if ($backups->isNotEmpty()) {
                DB::afterCommit(fn () => $backups->each(fn (RouterBackup $backup) => app(RouterBackups::class)->deleteFile($backup)));
            }
        });

        MikrotikDevice::updating(function (MikrotikDevice $device): void {
            if ($device->isDirty(['host', 'ssh_port']) && ! $device->isDirty('ssh_host_key')) {
                $device->ssh_host_key = null;
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('network.status_checks.enabled')) {
                $schedule->call(fn () => CheckRouterConnection::dispatchAll(
                    $this->app->make(TenantContext::class),
                    $this->app->make(TunnelPeerManager::class),
                ))->name('network:check-router-connections')->everyMinute()->withoutOverlapping(10)->onOneServer();
            }

            $schedule->call(fn () => RouterStatusHistory::prune($this->app->make(TenantContext::class)))
                ->name('network:prune-router-history')->daily()->onOneServer();
        });
    }

    private function fake(object $driver): object
    {
        if ($this->app->isProduction()) {
            throw new NetworkException('Fake network drivers cannot be used in production.');
        }

        return $driver;
    }
}
