<?php

namespace Tests\Feature\Hotspot;

use App\Contracts\VoucherService;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;

trait BuildsHotspot
{
    private int $nextTunnel = 2;

    protected function setUpHotspot(): void
    {
        config(['payments.simulator.auto_settle' => false, 'hotspot.portal_url' => 'https://wifi.example.com']);

        foreach (['client_id', 'client_secret', 'wallet_id', 'callback_secret'] as $field) {
            config(['payments.iotec.'.$field => null]);
        }
    }

    /** @return array{Account, MikrotikDevice} */
    protected function hotspotAccount(string $name = 'Acme', array $attributes = []): array
    {
        app(TenantContext::class)->set(null);
        $account = Account::query()->create($attributes + ['company_name' => $name, 'status' => 'trial']);

        return [$account, $this->hotspotRouter($account)];
    }

    protected function hotspotRouter(Account $account, array $connection = []): MikrotikDevice
    {
        return $this->as($account, function () use ($account, $connection) {
            $site = Site::query()->create(['account_id' => $account->id, 'name' => 'Site '.$this->nextTunnel, 'status' => 'active']);
            $router = MikrotikDevice::query()->create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'name' => 'Router '.$this->nextTunnel,
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'pending',
            ]);

            RouterConnection::query()->create($connection + [
                'account_id' => $account->id,
                'mikrotik_device_id' => $router->id,
                'mode' => RouterMode::Managed,
                'status' => RouterConnectionStatus::Online,
                'tunnel_ip' => '10.200.0.'.$this->nextTunnel++,
                'radius_secret' => 'router-secret',
                'hotspot_enabled' => true,
                'service_subnet' => '10.10.0.0/22',
            ]);

            return $router;
        });
    }

    protected function package(Account $account, array $attributes = []): Package
    {
        return $this->as($account, fn () => Package::factory()->hotspot()->create($attributes));
    }

    protected function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    protected function as(Account $account, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($account, $callback);
    }

    protected function portal(Account $account, MikrotikDevice $router, string $name = 'show', array $parameters = []): string
    {
        return route('captive.'.$name, ['slug' => $account->slug, 'router' => $router->id] + $parameters);
    }

    protected function arrival(string $login = 'http://10.10.2.1/login'): array
    {
        return ['mac' => 'aa:bb:cc:dd:ee:ff', 'ip' => '10.10.2.20', 'link-login-only' => $login];
    }

    protected function newBrowser(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        app(TenantContext::class)->set(null);
    }

    protected function unbindVouchers(): void
    {
        $this->app->offsetUnset(VoucherService::class);
        $this->app->forgetInstance(VoucherService::class);
    }
}
