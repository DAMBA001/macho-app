<?php

namespace Tests\Feature;

use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use App\Models\Account;
use App\Models\Site;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\GatewayHealth;
use App\Models\DetectedDevice;
use App\Models\MikrotikFingerprint;
use App\Models\FreeScanAttempt;
use App\Services\FreeScanService;
use App\Services\MikrotikScanParserService;
use App\Services\MikrotikScannerService;

class MikrotikFreeScanTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    protected function createUserAndAccount()
    {
        $account = Account::create([
            'company_name' => 'TestCo',
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'email_verified_at' => now(),
        ]);

        return [$user, $account];
    }

    public function test_mock_test_connection_marks_online()
    {
        [$user, $account] = $this->createUserAndAccount();

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Site A',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Mock MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user)
            ->post(route('mikrotik-devices.test', [$site, $device]));

        $response->assertRedirect(route('sites.show', $site));
        $response->assertSessionHas('success', 'Mock connection successful. This simulates a reachable MikroTik.');

        $this->assertEquals('online', $device->fresh()->status);
        $this->assertNotNull($device->fresh()->last_seen_at);
    }

    public function test_browser_scan_for_aps_uses_field_scan_path_and_can_repeat()
    {
        [$user, $account] = $this->createUserAndAccount();

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Site B',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Mock MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);

        $response1 = $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]));

        $scanResult = ScanResult::firstOrFail();

        $response1->assertRedirect(route('scan-results.show', $scanResult));
        $response1->assertSessionHas('success');

        $this->assertDatabaseCount('scan_results', 1);
        $this->assertDatabaseCount('gateway_health', 1);
        $this->assertDatabaseCount('detected_devices', 8);
        $this->assertDatabaseCount('mikrotik_fingerprints', 1);
        $this->assertDatabaseCount('free_scan_attempts', 1);
        $this->assertSame('field_scan', $scanResult->scan_type);
        $this->assertSame(1, $scanResult->raw_summary_json['evidence_schema_version']);
        $this->assertSame('collected', $scanResult->raw_summary_json['source_status']['bridge_hosts']['status']);
        $this->assertSame('collected', $scanResult->raw_summary_json['source_status']['hotspot_active']['status']);
        $this->assertSame('collected', $scanResult->raw_summary_json['source_status']['ppp_active']['status']);
        $this->assertSame('collected', $scanResult->raw_summary_json['source_status']['ip_neighbors']['status']);
        $this->assertNotEmpty($scanResult->raw_summary_json['evidence']);
        $this->assertNotEmpty($scanResult->raw_summary_json['mac_evidence']);

        $response2 = $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]));

        $response2->assertRedirect(route('scan-results.show', ScanResult::latest('id')->first()));
        $response2->assertSessionHas('success');

        $this->assertDatabaseCount('scan_results', 2);
        $this->assertDatabaseCount('free_scan_attempts', 2);
    }

    public function test_browser_scan_for_aps_bypasses_free_scan_fingerprint_limit()
    {
        [$firstUser, $firstAccount] = $this->createUserAndAccount();
        [$secondUser, $secondAccount] = $this->createUserAndAccount();

        $firstSite = Site::create([
            'account_id' => $firstAccount->id,
            'name' => 'First Site',
        ]);

        $secondSite = Site::create([
            'account_id' => $secondAccount->id,
            'name' => 'Second Site',
        ]);

        $firstDevice = MikrotikDevice::create([
            'account_id' => $firstAccount->id,
            'site_id' => $firstSite->id,
            'name' => 'Same Fingerprint Gateway',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);

        $secondDevice = MikrotikDevice::create([
            'account_id' => $secondAccount->id,
            'site_id' => $secondSite->id,
            'name' => 'Same Fingerprint Gateway Copy',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);

        $this->actingAs($firstUser)
            ->post(route('mikrotik-devices.free-scan', [$firstSite, $firstDevice]))
            ->assertSessionHas('success');

        $secondMockFingerprint = app(\App\Services\FreeScanService::class)->mockScanData($secondDevice)['fingerprint'];

        MikrotikFingerprint::query()->firstOrFail()->update([
            'gateway_mac' => $secondMockFingerprint['gateway_mac'],
            'fingerprint_hash' => $secondMockFingerprint['fingerprint_hash'],
        ]);

        $this->actingAs($secondUser)
            ->post(route('mikrotik-devices.free-scan', [$secondSite, $secondDevice]))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('scan_results', 2);
        $this->assertDatabaseCount('mikrotik_fingerprints', 1);
        $this->assertDatabaseCount('free_scan_attempts', 2);
    }

    public function test_real_test_connection_process_failure_does_not_mark_gateway_offline()
    {
        config(['services.mikrotik.scanner_mode' => 'real']);

        app()->bind(MikrotikScannerService::class, function () {
            return new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function testConnection(MikrotikDevice $device): array
                {
                    return [
                        'success' => false,
                        'error_code' => 'scanner_failed',
                        'stage' => 'laravel_process',
                        'safe_message' => 'MikroTik scanner failed.',
                        'process_exit_code' => 1,
                        'stdout_length' => 0,
                        'stderr_length' => 42,
                    ];
                }
            };
        });

        [$user, $account] = $this->createUserAndAccount();

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Site C',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Process Failure Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'encrypted_password' => 'secret',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.test', [$site, $device]))
            ->assertRedirect(route('sites.show', $site))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'App scanner process failed.')
                && str_contains($message, 'gateway ID ' . $device->id)
                && str_contains($message, 'scanner_failed / laravel_process / exit=1 / stdout=0 / stderr=42'));

        $this->assertSame('online', $device->fresh()->status);
    }

    public function test_real_test_connection_network_failure_marks_gateway_offline()
    {
        config(['services.mikrotik.scanner_mode' => 'real']);

        app()->bind(MikrotikScannerService::class, function () {
            return new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function testConnection(MikrotikDevice $device): array
                {
                    return [
                        'success' => false,
                        'error_code' => 'cannot_reach_host',
                        'stage' => 'tcp_check',
                        'safe_message' => 'Cannot reach host.',
                        'process_exit_code' => 0,
                        'stdout_length' => 160,
                        'stderr_length' => 0,
                    ];
                }
            };
        });

        [$user, $account] = $this->createUserAndAccount();

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Site D',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Offline Gateway',
            'host' => '10.10.0.2',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'encrypted_password' => 'secret',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.test', [$site, $device]))
            ->assertRedirect(route('sites.show', $site))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Cannot reach host.')
                && str_contains($message, 'cannot_reach_host / tcp_check / exit=0 / stdout=160 / stderr=0'));

        $this->assertSame('offline', $device->fresh()->status);
    }

    public function test_field_scan_command_saves_scan_after_free_scan_limit_is_used()
    {
        config(['services.mikrotik.scanner_mode' => 'real']);

        app()->bind(MikrotikScannerService::class, function () {
            return new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function scanForAps(MikrotikDevice $device): array
                {
                    return app(FreeScanService::class)->mockScanData($device);
                }
            };
        });

        [$user, $account] = $this->createUserAndAccount();

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Field Site',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Field Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'encrypted_password' => 'secret',
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertSessionHas('success');

        $this->artisan('macho:field-scan', ['gateway' => $device->id])
            ->expectsOutputToContain('scan result URL: http://127.0.0.1:8080/scan-results/')
            ->expectsOutputToContain('detected devices: 8')
            ->expectsOutputToContain('AP candidates: 5')
            ->expectsOutputToContain('gateway health: status=online')
            ->assertExitCode(0);

        $this->assertDatabaseCount('scan_results', 2);
        $this->assertDatabaseHas('scan_results', [
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'field_scan',
            'scan_status' => 'success',
        ]);
        $this->assertDatabaseCount('gateway_health', 2);
        $this->assertDatabaseCount('detected_devices', 16);
        $this->assertDatabaseCount('free_scan_attempts', 2);
    }
}
