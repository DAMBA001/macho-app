<?php

namespace Tests\Feature\Network;

use App\Contracts\RouterClient;
use App\Enums\RouterMode;
use App\Services\Network\ApiRouterClient;
use App\Services\Network\CommandTunnelPeerManager;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterOsApiSocket;
use App\Services\Network\WireGuardKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class RouterClientTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_read_only_connections_refuse_writes(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router, RouterMode::ReadOnly);

        $this->assertNotEmpty($this->client()->execute($connection, '/system identity print'));

        // A changed in-memory copy does not grant access.
        $connection->mode = RouterMode::Managed;

        foreach (['/ip/address/add', '/system/reboot', '/user/set', '/ip/hotspot/active/remove'] as $command) {
            try {
                $this->client()->execute($connection, $command);
                $this->fail("{$command} was allowed.");
            } catch (NetworkException $exception) {
                $this->assertStringContainsString('read-only', $exception->getMessage());
            }
        }

        $this->expectException(NetworkException::class);
        $this->client()->execute($connection, '/ip/address/print', ['file' => 'dump']);
    }

    public function test_client_only_contacts_the_stored_tunnel_address(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);
        $connection->tunnel_ip = '8.8.8.8';

        $this->client()->execute($connection, '/ip/address/add', ['address' => '10.0.0.1/24']);
        $this->assertSame('10.200.0.2', end($this->client()->commands)['host']);

        $connection->save();
        $this->expectException(NetworkException::class);
        $this->client()->execute($connection, '/system/identity/print');
    }

    public function test_client_follows_the_current_tenant_scope(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->app->forgetScopedInstances();
        $this->tenant($account);

        $this->assertNotEmpty($this->client()->execute($connection, '/system/identity/print'));
    }

    public function test_malformed_commands_are_rejected(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        foreach (['print', '/ip/address/print;reboot', '/ip/address/print\n/system/reboot'] as $command) {
            try {
                $this->client()->execute($connection, $command);
                $this->fail('A malformed command was accepted.');
            } catch (NetworkException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_api_client_speaks_the_routeros_protocol(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $socket = $this->socket([
            ['!done'],
            ['!re', '=.id=*1', '=name=ether1', '=comment='.str_repeat('x', 200)],
            ['!done'],
        ]);

        $rows = app(ApiRouterClient::class)->execute($connection, '/interface/print', ['?name' => 'ether1', 'detail' => true]);

        $this->assertSame(['10.200.0.2', 8728], $socket->target);
        $this->assertSame('ether1', $rows[0]['name']);
        $this->assertSame(200, strlen($rows[0]['comment']));

        $sent = stream_get_contents($socket->peer);
        $this->assertStringContainsString('/login', $sent);
        $this->assertStringContainsString('=name='.$connection->api_username, $sent);
        $this->assertStringContainsString('/interface/print', $sent);
        $this->assertStringContainsString('?name=ether1', $sent);
        $this->assertStringContainsString('=detail=yes', $sent);
    }

    public function test_api_client_reports_traps(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->socket([['!done'], ['!trap', '=message=no such item'], ['!done']]);

        $this->expectExceptionMessage('no such item');
        app(ApiRouterClient::class)->execute($connection, '/ip/address/remove', ['.id' => '*9']);
    }

    public function test_api_client_enforces_read_only_before_connecting(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router, RouterMode::ReadOnly);
        $socket = $this->socket([]);

        try {
            app(ApiRouterClient::class)->execute($connection, '/ip/address/add');
            $this->fail('A write was allowed.');
        } catch (NetworkException) {
            $this->assertNull($socket->target);
        }
    }

    public function test_command_peer_manager_runs_wg(): void
    {
        $key = WireGuardKeys::generate()['public'];
        config(['network.wireguard.command' => 'sudo -n wg', 'network.wireguard.interface' => 'wg0', 'network.wireguard.public_key' => null]);

        Process::fake([
            '*public-key*' => Process::result($key."\n"),
            '*latest-handshakes*' => Process::result($key."\t1700000000\n"),
            '*' => Process::result(''),
        ]);

        $manager = new CommandTunnelPeerManager;
        $this->assertSame($key, $manager->serverPublicKey());
        $manager->addPeer($key, '10.200.0.2');
        $manager->removePeer($key);
        $this->assertSame([$key => 1_700_000_000], $manager->handshakes());

        Process::assertRan(fn (PendingProcess $process) => $process->command === ['sudo', '-n', 'wg', 'set', 'wg0', 'peer', $key, 'allowed-ips', '10.200.0.2/32']);
        Process::assertRan(fn (PendingProcess $process) => $process->command === ['sudo', '-n', 'wg', 'set', 'wg0', 'peer', $key, 'remove']);

        Process::fake(['*' => Process::result('', 'denied', 1)]);
        $this->expectException(NetworkException::class);
        $manager->removePeer($key);
    }

    public function test_fake_drivers_are_refused_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->app->forgetInstance(RouterClient::class);

        $this->expectException(NetworkException::class);
        app(RouterClient::class);
    }

    /** @param list<list<string>> $replies */
    private function socket(array $replies): RouterOsApiSocket
    {
        $socket = new class($replies) extends RouterOsApiSocket
        {
            public ?array $target = null;

            public $peer;

            public function __construct(private readonly array $replies) {}

            public function open(string $host, int $port, int $connectTimeout, int $timeout)
            {
                $this->target = [$host, $port];
                [$client, $this->peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

                foreach ($this->replies as $reply) {
                    $bytes = '';
                    foreach ($reply as $word) {
                        $bytes .= ApiRouterClient::encodeLength(strlen($word)).$word;
                    }
                    fwrite($this->peer, $bytes."\0");
                }

                return $client;
            }
        };

        $this->app->instance(RouterOsApiSocket::class, $socket);

        return $socket;
    }
}
