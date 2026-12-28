<?php

namespace Tests\Feature\Network;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\User;
use App\Services\MikrotikScannerService;
use App\Services\Network\RouterEndpointValidator;
use App\Services\Network\SshHostKey;
use App\Services\RouterOsPushScriptGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RouterAccessTest extends TestCase
{
    use RefreshDatabase;

    private ?string $fakeDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'router_access.allowed_networks' => [],
            'router_access.allowed_ports' => ['22', '2222'],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->fakeDir !== null) {
            File::deleteDirectory($this->fakeDir);
        }

        parent::tearDown();
    }

    public static function blockedHosts(): array
    {
        return array_map(fn (string $host) => [$host], [
            '127.0.0.1',
            '0.0.0.0',
            '10.0.0.1',
            '172.16.4.1',
            '192.168.88.1',
            '100.64.0.1',
            '169.254.169.254',
            '192.0.2.1',
            '224.0.0.1',
            '255.255.255.255',
            '::1',
            'fe80::1',
            'fd00::1',
            '::ffff:127.0.0.1',
            '::ffff:10.0.0.1',
            'localhost',
            'router.local',
            'metadata.google.internal',
            '2130706433',
            '0x7f000001',
            '127.1',
            'http://8.8.8.8',
            '-oProxyCommand=x',
        ]);
    }

    #[DataProvider('blockedHosts')]
    public function test_internal_and_malformed_hosts_are_rejected(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(RouterEndpointValidator::class)->resolveHost($host);
    }

    public function test_public_hosts_and_approved_networks_are_allowed(): void
    {
        $validator = app(RouterEndpointValidator::class);

        $this->assertSame('8.8.4.4', $validator->validate('8.8.4.4', 22));
        $this->assertSame('2606:4700::1111', $validator->validate('2606:4700::1111', 2222));

        config(['router_access.allowed_networks' => ['10.20.0.0/16', '127.0.0.0/8', '169.254.0.0/16']]);

        $this->assertSame('10.20.3.4', $validator->resolveHost('10.20.3.4'));

        foreach (['10.21.0.1', '127.0.0.1', '169.254.169.254'] as $host) {
            try {
                $validator->resolveHost($host);
                $this->fail("{$host} should be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_hostnames_are_checked_against_every_resolved_address(): void
    {
        $validator = new class extends RouterEndpointValidator
        {
            protected function lookup(string $hostname): array
            {
                return match ($hostname) {
                    'edge.example.com' => ['8.8.4.4'],
                    'mixed.example.com' => ['8.8.4.4', '10.0.0.5'],
                    default => [],
                };
            }
        };

        $this->assertSame('8.8.4.4', $validator->resolveHost('Edge.Example.com.'));

        foreach (['mixed.example.com', 'missing.example.com'] as $host) {
            try {
                $validator->resolveHost($host);
                $this->fail("{$host} should be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_ports_outside_the_allowlist_are_rejected(): void
    {
        $validator = app(RouterEndpointValidator::class);
        config(['router_access.allowed_ports' => ['22', '2200-2210']]);

        $validator->validatePort(2205);
        $this->assertSame('22, 2200-2210', $validator->describePorts());

        $this->expectException(InvalidArgumentException::class);
        $validator->validatePort(5432);
    }

    public function test_gateway_form_rejects_disallowed_endpoints(): void
    {
        [$user, $site] = $this->network();
        $input = ['name' => 'Edge', 'host' => '127.0.0.1', 'ssh_port' => 6379, 'username' => 'reader', 'password' => 'router-secret', 'connection_type' => 'ssh'];

        $response = $this->actingAs($user)->post(route('mikrotik-devices.store', $site), $input);

        $response->assertSessionHasErrors(['host', 'ssh_port']);
        $this->assertArrayNotHasKey('password', session()->getOldInput());

        $this->actingAs($user)
            ->post(route('mikrotik-devices.store', $site), ['host' => '8.8.8.8', 'ssh_port' => 2222] + $input)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('mikrotik_devices', ['host' => '8.8.8.8', 'ssh_port' => 2222]);
    }

    public function test_scanner_refuses_disallowed_endpoints_before_starting(): void
    {
        [, , $device] = $this->network(['host' => '169.254.169.254']);
        $this->fakeScanner(['success' => true, 'host_key' => $this->hostKey('a')]);

        $result = app(MikrotikScannerService::class)->testConnection($device);

        $this->assertSame('endpoint_not_allowed', $result['error_code']);
        $this->assertFileDoesNotExist($this->fakeDir.'/args');
    }

    public function test_first_connection_pins_host_key_and_later_connections_send_it(): void
    {
        [, , $device] = $this->network();
        $key = $this->hostKey('a');
        $this->fakeScanner(['success' => true, 'host_key' => $key, 'connection' => ['host' => '8.8.4.4', 'username' => 'reader']]);

        $result = app(MikrotikScannerService::class)->testConnection($device);

        $this->assertTrue($result['success']);
        $this->assertArrayNotHasKey('username', $result['connection']);
        $this->assertContains('--allow-new-host-key', $this->scannerArgs());
        $this->assertSame($key, $device->fresh()->ssh_host_key);
        $this->assertDatabaseHas('audit_logs', ['action' => 'router.ssh_host_key_pinned', 'subject_id' => $device->id]);

        $this->assertTrue(app(MikrotikScannerService::class)->testConnection($device->fresh())['success']);
        $this->assertContains('--host-key='.$key, $this->scannerArgs());
        $this->assertNotContains('--allow-new-host-key', $this->scannerArgs());
    }

    public function test_mismatched_or_missing_host_keys_fail_closed(): void
    {
        [, , $device] = $this->network();
        $this->fakeScanner(['success' => true]);

        $this->assertSame('ssh_host_key_unverified', app(MikrotikScannerService::class)->testConnection($device)['error_code']);
        $this->assertNull($device->fresh()->ssh_host_key);

        $device->update(['ssh_host_key' => $this->hostKey('a')]);
        $this->fakeScanner(['success' => true, 'host_key' => $this->hostKey('b')]);
        $this->assertSame('ssh_host_key_mismatch', app(MikrotikScannerService::class)->testConnection($device)['error_code']);

        $this->fakeScanner(['success' => false, 'stage' => 'host_key', 'error' => 'SSH host key mismatch.']);
        $this->assertSame('ssh_host_key_mismatch', app(MikrotikScannerService::class)->testConnection($device)['error_code']);
        $this->assertSame($this->hostKey('a'), $device->fresh()->ssh_host_key);

        $device->update(['ssh_host_key' => 'not-a-key']);
        $this->assertSame('ssh_host_key_invalid', app(MikrotikScannerService::class)->testConnection($device)['error_code']);
    }

    public function test_pin_does_not_overwrite_a_concurrent_pin(): void
    {
        [, , $device] = $this->network();
        $stale = $device->fresh();
        $hostKeys = app(SshHostKey::class);

        $this->assertTrue($hostKeys->pin($device, $this->hostKey('a')));
        $this->assertFalse($hostKeys->pin($stale, $this->hostKey('b')));
        $this->assertSame($this->hostKey('a'), $device->fresh()->ssh_host_key);
    }

    public function test_pin_is_cleared_when_endpoint_changes_or_is_reset(): void
    {
        [, , $device] = $this->network(['ssh_host_key' => $this->hostKey('a')]);

        $device->update(['host' => '8.8.8.8']);
        $this->assertNull($device->fresh()->ssh_host_key);

        $device->update(['ssh_host_key' => $this->hostKey('b')]);
        $this->artisan('macho:reset-ssh-host-key', ['mikrotikDevice' => $device->id])->assertExitCode(0);
        $this->assertNull($device->fresh()->ssh_host_key);
    }

    public function test_router_credentials_are_hidden(): void
    {
        [$user, $site, $device] = $this->network();

        $serialized = $device->toArray();
        $this->assertArrayNotHasKey('encrypted_password', $serialized);
        $this->assertArrayNotHasKey('username', $serialized);
        $this->assertArrayNotHasKey('api_username', (new RouterConnection(['api_username' => 'api-user']))->toArray());

        Log::spy();
        $this->fakeScanner(['success' => false, 'stage' => 'ssh_connect', 'error' => 'Odd failure router-secret'], 'stderr router-secret', 1);

        $result = app(MikrotikScannerService::class)->testConnection($device);
        $this->assertStringNotContainsString('router-secret', json_encode($result));
        $this->assertArrayNotHasKey('safe_stderr_excerpt', $result);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $encoded = json_encode($context);

            return ! str_contains($encoded, 'router-secret') && ! str_contains($encoded, 'reader-account');
        });

        config(['services.mikrotik.scanner_mode' => 'real']);
        $this->actingAs($user)
            ->post(route('mikrotik-devices.test', [$site, $device]))
            ->assertSessionHas('error', fn (string $message) => ! str_contains($message, 'stderr_excerpt'));
    }

    public function test_push_scripts_require_certificate_checks(): void
    {
        [, , $device] = $this->network();
        $scripts = app(RouterOsPushScriptGenerator::class)->bundle($device);

        foreach (['basic_script', 'full_script'] as $name) {
            $this->assertSame(1, substr_count($scripts[$name], '/tool fetch'));
            $this->assertStringContainsString('/tool fetch url=$endpoint check-certificate=yes', $scripts[$name]);
            $this->assertStringContainsString(':if ([:pick $endpoint 0 8] != "https://")', $scripts[$name]);
        }
    }

    public function test_push_api_is_throttled(): void
    {
        [, , $device] = $this->network(['push_enabled' => true, 'push_token_hash' => Hash::make('macho_test_token')]);
        config(['router_access.push_rate_limits.per_device' => 3]);
        $url = route('api.mikrotik.snapshots.store', $device);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson($url, ['identity' => 'edge'], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        }

        $this->postJson($url, ['identity' => 'edge'], ['Authorization' => 'Bearer macho_test_token'])->assertStatus(429);
    }

    public function test_push_api_limits_one_ip_across_devices(): void
    {
        config(['router_access.push_rate_limits.per_ip' => 2]);

        $this->postJson('/api/v1/mikrotik/900001/snapshots', ['identity' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/mikrotik/900002/snapshots', ['identity' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/mikrotik/900003/snapshots', ['identity' => 'x'])->assertStatus(429);
    }

    private function network(array $overrides = []): array
    {
        $account = Account::create(['company_name' => 'Access Co', 'status' => 'trial']);
        $user = User::factory()->create(['account_id' => $account->id, 'role' => 'owner', 'email_verified_at' => now()]);
        $account->update(['owner_user_id' => $user->id]);
        $site = Site::create(['account_id' => $account->id, 'name' => 'Access Site']);
        $device = MikrotikDevice::create(array_merge([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Access Gateway',
            'host' => '8.8.4.4',
            'ssh_port' => 22,
            'username' => 'reader-account',
            'encrypted_password' => 'router-secret',
            'connection_type' => 'ssh',
            'status' => 'pending',
        ], $overrides));

        return [$user, $site, $device];
    }

    private function hostKey(string $seed): string
    {
        $type = 'ssh-ed25519';
        $blob = pack('N', strlen($type)).$type.pack('N', 32).str_repeat($seed, 32);

        return $type.' '.base64_encode($blob);
    }

    private function fakeScanner(array $output, string $stderr = '', int $exit = 0): void
    {
        $this->fakeDir ??= sys_get_temp_dir().'/router-access-'.uniqid();
        File::ensureDirectoryExists($this->fakeDir);
        file_put_contents($this->fakeDir.'/out', json_encode($output));
        file_put_contents($this->fakeDir.'/err', $stderr);
        $dir = escapeshellarg($this->fakeDir);
        file_put_contents($this->fakeDir.'/python', "#!/bin/sh\ncd {$dir}\nprintf '%s\\n' \"\$@\" > args\ncat out\ncat err >&2\nexit {$exit}\n");
        chmod($this->fakeDir.'/python', 0755);
        config(['services.mikrotik.python_binary' => $this->fakeDir.'/python']);
    }

    private function scannerArgs(): array
    {
        return file($this->fakeDir.'/args', FILE_IGNORE_NEW_LINES);
    }
}
