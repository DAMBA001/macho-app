<?php

namespace Tests\Feature\Network;

use App\Contracts\RouterClient;
use App\Contracts\RouterProvisioner;
use App\Enums\RouterMode;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\User;
use App\Services\Network\FakeRouterClient;
use App\Services\Network\FakeTunnelPeerManager;
use App\Services\Network\RouterConnectionMonitor;
use App\Services\Network\TunnelPeerManager;
use App\Services\Network\WireGuardRouterProvisioner;
use App\Tenancy\TenantContext;

trait BuildsRouters
{
    /** @return array{User, Account, Site, MikrotikDevice} */
    private function isp(string $name = 'Acme'): array
    {
        $account = Account::query()->create(['company_name' => $name, 'status' => 'trial']);
        $owner = $this->staff($account, 'owner');
        $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);
        $router = $this->router($site, $name.' Router');

        return [$owner, $account, $site, $router];
    }

    private function staff(Account $account, string $role): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function router(Site $site, string $name): MikrotikDevice
    {
        return MikrotikDevice::query()->create([
            'account_id' => $site->account_id,
            'site_id' => $site->id,
            'name' => $name,
            'host' => '8.8.4.4',
            'ssh_port' => 22,
            'username' => 'admin',
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);
    }

    private function tenant(Account $account): void
    {
        app(TenantContext::class)->set($account);
    }

    private function provisioner(): WireGuardRouterProvisioner
    {
        return app(RouterProvisioner::class);
    }

    private function peers(): FakeTunnelPeerManager
    {
        return app(TunnelPeerManager::class);
    }

    private function client(): FakeRouterClient
    {
        return app(RouterClient::class);
    }

    private function tokenFrom(string $command): string
    {
        $this->assertSame(1, preg_match('#/router-setup/([A-Za-z0-9]{48})#', $command, $matches));

        return $matches[1];
    }

    private function connect(MikrotikDevice $router, RouterMode $mode = RouterMode::Managed): RouterConnection
    {
        $command = $this->provisioner()->issueSetupCommand($router, $mode);
        $this->assertNotNull($this->provisioner()->redeemSetupToken($this->tokenFrom($command)));

        $connection = RouterConnection::query()->where('mikrotik_device_id', $router->id)->firstOrFail();

        return app(RouterConnectionMonitor::class)->check($connection);
    }
}
