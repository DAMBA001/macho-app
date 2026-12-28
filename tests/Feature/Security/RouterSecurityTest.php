<?php

namespace Tests\Feature\Security;

use App\Models\RouterBackup;
use App\Services\MikrotikScannerService;
use App\Services\Network\RouterEndpointValidator;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Feature\Network\BuildsRouters;
use Tests\TestCase;

class RouterSecurityTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_tunnel_range_ssh_endpoints_are_limited_to_the_workspaces_own_routers(): void
    {
        [, $account, , $router] = $this->isp();
        [, $otherAccount, , $otherRouter] = $this->isp('Other');
        $this->tenant($account);
        $own = $this->connect($router)->tunnel_ip;
        $this->tenant($otherAccount);
        $foreign = $this->connect($otherRouter)->tunnel_ip;

        config(['router_access.allowed_networks' => ['10.200.0.0/16', '10.20.0.0/16']]);
        $validator = app(RouterEndpointValidator::class);
        $this->tenant($account);

        $this->assertSame($own, $validator->resolveHost($own));
        $this->assertSame('10.20.1.1', $validator->resolveHost('10.20.1.1'));

        foreach ([$foreign, '10.200.0.1', '10.200.9.9', '::ffff:'.$foreign] as $host) {
            try {
                $validator->resolveHost($host);
                $this->fail("{$host} should be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // The scanner checks the router's own workspace even without an active one.
        app(TenantContext::class)->set(null);
        $this->assertSame($own, $validator->validate($own, 22, $account->id));

        $router->forceFill(['host' => $foreign])->save();
        $result = app(MikrotikScannerService::class)->testConnection($router);
        $this->assertSame('endpoint_not_allowed', $result['error_code'] ?? null);
    }

    public function test_router_api_still_reaches_routers_over_the_wireguard_tunnel(): void
    {
        config(['router_access.allowed_networks' => []]);
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->assertNotEmpty($this->client()->execute($connection, '/system/identity/print'));
        $this->assertSame($connection->tunnel_ip, end($this->client()->commands)['host']);
    }

    public function test_additional_reserved_ranges_are_rejected(): void
    {
        config(['router_access.allowed_networks' => ['0.0.0.0/0', '::/0']]);

        foreach (['192.31.196.1', '192.52.193.1', '192.175.48.1', '3fff::1'] as $host) {
            try {
                app(RouterEndpointValidator::class)->resolveHost($host);
                $this->fail("{$host} should be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_backup_download_returns_to_the_router_page_after_confirmation(): void
    {
        Storage::fake('local');
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);
        app(TenantContext::class)->set(null);

        $this->actingAs($owner)->post(route('routers.backups.store', $router))->assertSessionHas('success');
        $this->tenant($account);
        $backup = RouterBackup::query()->sole();
        app(TenantContext::class)->set(null);

        $download = route('routers.backups.download', [$router, $backup->id]);
        $this->withoutPasswordConfirmation()->get($download)->assertRedirect(route('password.confirm'));
        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect(route('routers.show', $router));
        $this->get($download)->assertOk();
    }
}
