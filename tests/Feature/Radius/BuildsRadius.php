<?php

namespace Tests\Feature\Radius;

use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;

trait BuildsRadius
{
    private int $nextIp = 2;

    /** @return array{Account, MikrotikDevice, Subscriber} */
    private function isp(string $name = 'Acme', array $subscriber = []): array
    {
        app(TenantContext::class)->set(null);
        $account = Account::query()->create(['company_name' => $name, 'status' => 'trial']);
        app(TenantContext::class)->set($account);

        $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);
        $router = $this->router($site);
        $subscriber = Subscriber::factory()->create(['account_id' => $account->id, 'username' => 'alice', ...$subscriber]);

        return [$account, $router, $subscriber];
    }

    private function router(Site $site): MikrotikDevice
    {
        $router = MikrotikDevice::query()->create([
            'account_id' => $site->account_id,
            'site_id' => $site->id,
            'name' => 'Router '.$this->nextIp,
            'host' => '8.8.4.4',
            'ssh_port' => 22,
            'username' => 'admin',
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);

        RouterConnection::query()->create([
            'account_id' => $site->account_id,
            'mikrotik_device_id' => $router->id,
            'mode' => RouterMode::Managed,
            'status' => RouterConnectionStatus::Online,
            'tunnel_ip' => '10.200.0.'.$this->nextIp++,
            'radius_secret' => 'router-secret-'.$router->id,
        ]);

        return $router;
    }

    private function tunnelIp(MikrotikDevice $router): string
    {
        return app(TenantContext::class)->runAs((int) $router->account_id, fn () => $router->routerConnection()->value('tunnel_ip'));
    }
}
