<?php

namespace Tests\Feature\Network;

use App\Contracts\RouterClient;
use App\Contracts\RouterProvisioner;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Events\RouterCameOnline;
use App\Events\RouterWentOffline;
use App\Jobs\Network\CheckRouterConnection;
use App\Jobs\Network\ConfigureRouterServices;
use App\Models\AuditLog;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Services\Network\FakeRouterClient;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterConnectionMonitor;
use App\Services\Network\RouterOsScript;
use App\Services\Network\RouterSetupScript;
use App\Services\Network\WireGuardKeys;
use App\Services\Network\WireGuardRouterProvisioner;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RouterProvisionerTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_contracts_are_bound(): void
    {
        $this->assertInstanceOf(WireGuardRouterProvisioner::class, app(RouterProvisioner::class));
        $this->assertInstanceOf(FakeRouterClient::class, app(RouterClient::class));
    }

    public function test_setup_token_is_hashed_and_works_once(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);

        $command = $this->provisioner()->issueSetupCommand($router);
        $token = $this->tokenFrom($command);
        $connection = RouterConnection::query()->sole();

        $this->assertSame(hash('sha256', $token), $connection->setup_token_hash);
        $this->assertSame(RouterMode::ReadOnly, $connection->mode);
        $this->assertSame([$connection->tunnel_public_key => '10.200.0.2'], $this->peers()->peers);

        $privateKey = $connection->tunnel_private_key;
        app(TenantContext::class)->set(null);

        $this->call('HEAD', route('router-setup.download', $token))->assertStatus(405);

        $response = $this->get(route('router-setup.download', $token))->assertOk();
        $script = $response->getContent();

        $this->assertStringContainsString('/interface wireguard add', $script);
        $this->assertStringContainsString('private-key="'.$privateKey.'"', $script);
        $this->assertStringContainsString('address="10.200.0.2/16"', $script);
        $this->assertStringContainsString('/user add name="'.$connection->api_username.'"', $script);
        $this->assertStringContainsString('policy="read,test,api"', $script);
        $this->assertStringContainsString('/radius add', $script);
        $this->assertStringContainsString('secret="'.$connection->radius_secret.'"', $script);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->get(route('router-setup.download', $token))->assertNotFound();

        $this->tenant($account);
        $connection->refresh();
        $this->assertNull($connection->setup_token_hash);
        $this->assertNull($connection->tunnel_private_key);
        $this->assertSame(RouterConnectionStatus::Connecting, $connection->status);
        $this->assertTrue(AuditLog::query()->where('action', 'router.setup_downloaded')->exists());
    }

    public function test_expired_and_replaced_tokens_are_rejected(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);

        $first = $this->tokenFrom($this->provisioner()->issueSetupCommand($router));
        $firstKey = RouterConnection::query()->sole()->tunnel_public_key;
        $second = $this->tokenFrom($this->provisioner()->issueSetupCommand($router));

        $this->get(route('router-setup.download', $first))->assertNotFound();
        $this->assertArrayNotHasKey($firstKey, $this->peers()->peers);
        $this->assertSame('10.200.0.2', RouterConnection::query()->sole()->tunnel_ip);

        $this->travel(16)->minutes();
        $this->get(route('router-setup.download', $second))->assertNotFound();
    }

    public function test_download_route_is_throttled(): void
    {
        config(['network.setup.rate_limit_per_minute' => 2]);
        $url = route('router-setup.download', str_repeat('a', 48));

        $this->get($url)->assertNotFound();
        $this->get($url)->assertNotFound();
        $this->get($url)->assertStatus(429);
    }

    public function test_script_values_are_escaped(): void
    {
        $this->assertSame('"a\\"b\\\\c\\$d\\?e\\0Af"', RouterOsScript::quote("a\"b\\c\$d?e\nf"));

        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->provisioner()->issueSetupCommand($router, RouterMode::Managed);
        $connection = RouterConnection::query()->sole();
        $connection->api_password = 'x"; /system reset-configuration';

        $script = app(RouterSetupScript::class)->generate($connection);

        $this->assertStringContainsString('password="x\"; /system reset-configuration"', $script);
        $this->assertStringContainsString('policy="read,write,test,sensitive,reboot,api"', $script);
    }

    public function test_setup_requires_https_and_an_endpoint(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);

        config(['network.setup.allow_insecure_url' => false, 'network.setup.base_url' => 'http://billing.test']);

        try {
            $this->provisioner()->issueSetupCommand($router);
            $this->fail('An HTTP setup URL was accepted.');
        } catch (NetworkException) {
            $this->assertSame(0, RouterConnection::query()->count());
        }

        config(['network.setup.base_url' => 'https://billing.test']);
        $command = $this->provisioner()->issueSetupCommand($router);
        $this->assertStringContainsString('url="https://billing.test/router-setup/', $command);
        $this->assertStringContainsString('check-certificate="yes"', $command);

        config(['network.wireguard.endpoint_host' => null]);
        $this->expectException(NetworkException::class);
        $this->provisioner()->issueSetupCommand($router);
    }

    public function test_failed_peer_creation_leaves_no_connection(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->peers()->failing = true;

        try {
            $this->provisioner()->issueSetupCommand($router);
            $this->fail('Setup succeeded without a peer.');
        } catch (NetworkException) {
            $this->assertSame(0, RouterConnection::query()->count());
        }
    }

    public function test_tunnel_addresses_are_unique_across_accounts_and_reused_after_release(): void
    {
        config(['network.tunnel.range' => '10.99.0.0/29']);
        [, $one, $site, $router] = $this->isp();
        [, $two, , $foreign] = $this->isp('Two');

        $this->tenant($one);
        $this->provisioner()->issueSetupCommand($router);
        $this->tenant($two);
        $this->provisioner()->issueSetupCommand($foreign);
        $this->assertSame('10.99.0.3', RouterConnection::query()->sole()->tunnel_ip);

        $this->tenant($one);
        $connection = RouterConnection::query()->sole();
        $this->provisioner()->release($connection);
        $this->assertArrayNotHasKey($connection->tunnel_public_key, $this->peers()->peers);

        $this->provisioner()->issueSetupCommand($this->router($site, 'Next'));
        $this->assertSame('10.99.0.2', RouterConnection::query()->sole()->tunnel_ip);

        foreach (range(1, 3) as $index) {
            $this->provisioner()->issueSetupCommand($this->router($site, 'R'.$index));
        }

        $this->expectExceptionMessage('No tunnel addresses are left');
        $this->provisioner()->issueSetupCommand($this->router($site, 'Overflow'));
    }

    public function test_release_keeps_the_connection_when_the_peer_cannot_be_removed(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);
        $this->peers()->failing = true;

        try {
            $this->provisioner()->release($connection);
            $this->fail('Release ignored a failed peer removal.');
        } catch (NetworkException) {
            $this->assertSame(1, RouterConnection::query()->count());
        }
    }

    public function test_services_refuse_another_accounts_records(): void
    {
        [, $one] = $this->isp();
        [, $two, , $foreign] = $this->isp('Two');
        $this->tenant($two);
        $connection = $this->connect($foreign);
        $this->tenant($one);

        foreach ([
            fn () => $this->provisioner()->issueSetupCommand($foreign),
            fn () => $this->provisioner()->release($connection),
            fn () => $this->provisioner()->configureServices($connection, ['pppoe'], ['ether2']),
            fn () => $this->client()->execute($connection, '/system/identity/print'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Another account was reachable.');
            } catch (NetworkException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_configure_services_is_queued_on_the_network_queue(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);
        Queue::fake();

        $operation = $this->provisioner()->configureServices($connection, ['hotspot'], ['ether2']);

        $this->assertSame(RouterOperationStatus::Queued, $operation->status);
        Queue::assertPushedOn('network', ConfigureRouterServices::class);

        try {
            $this->provisioner()->configureServices($connection, ['pppoe'], ['ether3']);
            $this->fail('A second operation was queued.');
        } catch (NetworkException) {
            $this->assertSame(1, RouterOperation::query()->count());
        }

        app(TenantContext::class)->set(null);
        app()->call([new ConfigureRouterServices($account->id, $operation->id), 'handle']);

        $this->tenant($account);
        $this->assertSame(RouterOperationStatus::Succeeded, $operation->fresh()->status);
        $this->assertTrue($connection->fresh()->hotspot_enabled);
        $this->assertFalse($connection->fresh()->pppoe_enabled);
        $this->assertContains('/ip/hotspot/add', $this->client()->executed());
    }

    public function test_both_templates_share_the_hotspot_bridge(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $operation = $this->provisioner()->configureServices($connection, ['pppoe', 'hotspot'], ['ether2'], '10.10.0.0/22');

        $this->assertSame(RouterOperationStatus::Succeeded, $operation->status);
        $commands = collect($this->client()->commands);
        $this->assertSame('macho-hotspot', $commands->firstWhere('command', '/interface/pppoe-server/server/add')['arguments']['interface']);
        $this->assertSame('received', $commands->firstWhere('command', '/ip/hotspot/profile/add')['arguments']['radius-interim-update']);
        $pools = $commands->where('command', '/ip/pool/add')->mapWithKeys(fn ($command) => [$command['arguments']['name'] => $command['arguments']['ranges']]);
        $this->assertSame('10.10.0.2-10.10.1.254', $pools['macho-pppoe']);
        $this->assertSame('10.10.2.2-10.10.3.254', $pools['macho-hotspot']);
    }

    public function test_hotspot_template_allows_the_captive_portal_in_the_walled_garden(): void
    {
        config(['hotspot.portal_url' => 'https://portal.example.com']);
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $operation = $this->provisioner()->configureServices($connection, ['hotspot'], ['ether2']);
        $this->assertSame(RouterOperationStatus::Succeeded, $operation->status);

        $commands = collect($this->client()->commands);
        $http = $commands->firstWhere('command', '/ip/hotspot/walled-garden/add')['arguments'];
        $this->assertSame('portal.example.com', $http['dst-host']);
        $this->assertSame('allow', $http['action']);
        $this->assertSame('macho-hotspot', $http['server']);

        $ip = $commands->firstWhere('command', '/ip/hotspot/walled-garden/ip/add')['arguments'];
        $this->assertSame('portal.example.com', $ip['dst-host']);
        $this->assertSame('accept', $ip['action']);
        $this->assertSame(443, $ip['dst-port']);

        config(['hotspot.portal_url' => null, 'app.url' => 'http://203.0.113.10:8000']);
        $this->client()->commands = [];
        $this->provisioner()->configureServices($connection->fresh(), ['hotspot'], ['ether2']);
        $ip = collect($this->client()->commands)->firstWhere('command', '/ip/hotspot/walled-garden/ip/add')['arguments'];
        $this->assertSame('203.0.113.10', $ip['dst-address']);
        $this->assertSame(8000, $ip['dst-port']);
    }

    public function test_pppoe_template_leaves_the_walled_garden_alone(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->provisioner()->configureServices($connection, ['pppoe'], ['ether2']);

        $this->assertNotContains('/ip/hotspot/walled-garden/add', $this->client()->executed());
    }

    public function test_invalid_service_requests_are_rejected(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        foreach ([
            [[], ['ether2'], null],
            [['vpn'], ['ether2'], null],
            [['pppoe'], [], null],
            [['pppoe'], ['macho-mgmt'], null],
            [['pppoe'], ['ether2; reboot'], null],
            [['pppoe'], ['ether2'], '8.8.8.0/24'],
            [['pppoe'], ['ether2'], '10.200.4.0/24'],
            [['pppoe'], ['ether2'], 'nonsense'],
        ] as [$services, $ports, $subnet]) {
            try {
                $this->provisioner()->configureServices($connection, $services, $ports, $subnet);
                $this->fail('An invalid request was accepted.');
            } catch (NetworkException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->provisioner()->changeMode($connection, RouterMode::ReadOnly);
        $this->expectException(NetworkException::class);
        $this->provisioner()->configureServices($connection, ['pppoe'], ['ether2']);
    }

    public function test_failed_configuration_is_recorded(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $missing = $this->provisioner()->configureServices($connection, ['pppoe'], ['ether99']);
        $this->assertSame(RouterOperationStatus::Failed, $missing->status);
        $this->assertStringContainsString('ether99', $missing->error);

        $this->client()->respond('/ip/route/print', [['immediate-gw' => '192.0.2.1%ether1']]);
        $uplink = $this->provisioner()->configureServices($connection, ['pppoe'], ['ether1']);
        $this->assertSame(RouterOperationStatus::Failed, $uplink->status);

        $this->assertFalse($connection->fresh()->pppoe_enabled);
    }

    public function test_status_checks_dispatch_events_and_restore_peers(): void
    {
        Event::fake([RouterCameOnline::class, RouterWentOffline::class]);
        [, $account, , $router] = $this->isp();
        $this->tenant($account);

        $connection = $this->connect($router);
        Event::assertDispatchedTimes(RouterCameOnline::class, 1);
        $this->assertSame('FakeRouter'.$router->id, $router->fresh()->router_identity);

        $this->peers()->peers = [];
        $this->client()->offline = true;
        app(TenantContext::class)->set(null);
        CheckRouterConnection::dispatchAll(app(TenantContext::class), $this->peers());

        $this->assertArrayHasKey($connection->tunnel_public_key, $this->peers()->peers);
        $this->tenant($account);
        $this->assertSame(RouterConnectionStatus::Offline, $connection->fresh()->status);
        Event::assertDispatchedTimes(RouterWentOffline::class, 1);

        $this->client()->offline = false;
        $this->peers()->handshakeTimes[$connection->tunnel_public_key] = 1_800_000_000;
        $checked = app(RouterConnectionMonitor::class)->check($connection->fresh());
        $this->assertSame(1_800_000_000, $checked->last_handshake_at->getTimestamp());
    }

    public function test_generated_keys_are_valid_wireguard_keys(): void
    {
        $keys = WireGuardKeys::generate();

        $this->assertTrue(WireGuardKeys::isValid($keys['private']));
        $this->assertTrue(WireGuardKeys::isValid($keys['public']));
        $this->assertFalse(WireGuardKeys::isValid('--help'));
    }
}
