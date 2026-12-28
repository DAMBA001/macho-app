<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\MikrotikPullMonitoringRun;
use App\Models\NetworkFaultEvent;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use App\Services\MikrotikScanParserService;
use App\Services\MikrotikScannerService;
use App\Services\NetworkFaultIntelligenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class NetworkFaultIntelligenceTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_missing_high_confidence_ap_observation_creates_ap_fault_event(): void
    {
        [$user, $site, $gateway] = $this->network();
        $this->observation($gateway, [
            'mac_address' => 'AA:BB:CC:00:00:01',
            'hostname' => 'AP-East',
            'bridge_interface' => 'ether3',
            'device_category' => 'likely_ap',
            'confidence_score' => 90,
            'confidence_band' => 'High',
            'seen_count' => 3,
        ]);
        $scan = $this->scan($gateway);
        $this->detectedDevice($scan, ['mac_address' => 'AA:BB:CC:00:00:99']);

        $events = app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scan);

        $this->assertCount(1, $events);
        $this->assertDatabaseHas('network_fault_events', [
            'account_id' => $user->account_id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $gateway->id,
            'scan_result_id' => $scan->id,
            'severity' => 'high',
            'fault_type' => 'missing_infrastructure_device',
            'suspected_scope' => 'ap_or_cpe',
            'suspected_device_mac' => 'AA:BB:CC:00:00:01',
        ]);
    }

    public function test_missing_low_confidence_client_devices_do_not_create_high_severity(): void
    {
        [, , $gateway] = $this->network();
        $this->observation($gateway, [
            'mac_address' => 'AA:BB:CC:00:00:02',
            'hostname' => 'phone',
            'vendor' => 'Apple',
            'device_category' => 'client_unknown',
            'confidence_score' => 15,
            'confidence_band' => 'Low',
            'seen_count' => 1,
        ]);
        $scan = $this->scan($gateway);
        $this->detectedDevice($scan, ['mac_address' => 'AA:BB:CC:00:00:99']);

        $event = app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scan)->first();

        $this->assertSame('client_churn', $event->suspected_scope);
        $this->assertContains($event->severity, ['info', 'low']);
        $this->assertNotContains($event->severity, ['medium', 'high', 'critical']);
    }

    public function test_missing_devices_grouped_by_bridge_interface_create_downstream_event(): void
    {
        [, , $gateway] = $this->network();
        foreach ([1, 2] as $index) {
            $this->observation($gateway, [
                'mac_address' => 'AA:BB:CC:00:01:0' . $index,
                'hostname' => 'AP-Chain-' . $index,
                'bridge_interface' => 'ether4',
                'device_category' => 'likely_ap',
                'confidence_score' => 85,
                'confidence_band' => 'High',
                'seen_count' => 2,
            ]);
        }
        $scan = $this->scan($gateway);
        $this->detectedDevice($scan, ['mac_address' => 'AA:BB:CC:00:00:99', 'bridge_interface' => 'ether2']);

        $event = app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scan)->first();

        $this->assertSame('downstream_chain', $event->suspected_scope);
        $this->assertSame('ether4', $event->suspected_interface);
        $this->assertSame('high', $event->severity);
        $this->assertSame(2, $event->affected_observation_count);
    }

    public function test_gateway_unreachable_pull_run_creates_gateway_or_uplink_event(): void
    {
        [, , $gateway] = $this->network();
        $run = MikrotikPullMonitoringRun::create([
            'account_id' => $gateway->account_id,
            'site_id' => $gateway->site_id,
            'mikrotik_device_id' => $gateway->id,
            'status' => 'failed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'duration_ms' => 1000,
            'error_code' => 'cannot_reach_host',
            'error_message' => 'Cannot reach host.',
            'scanner_mode' => 'real',
        ]);

        $event = app(NetworkFaultIntelligenceService::class)->analyzePullMonitoringRun($run)->first();

        $this->assertSame('pull_monitoring_failed', $event->fault_type);
        $this->assertSame('uplink', $event->suspected_scope);
        $this->assertSame('high', $event->severity);
        $this->assertStringContainsString('router power', $event->recommendation);
    }

    public function test_duplicate_open_event_updates_instead_of_duplicating(): void
    {
        [, , $gateway] = $this->network();
        $this->observation($gateway, [
            'mac_address' => 'AA:BB:CC:00:00:01',
            'hostname' => 'AP-East',
            'device_category' => 'likely_ap',
            'confidence_score' => 90,
            'confidence_band' => 'High',
            'seen_count' => 3,
        ]);
        $scan = $this->scan($gateway);
        $this->detectedDevice($scan, ['mac_address' => 'AA:BB:CC:00:00:99']);

        app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scan);
        app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scan);

        $this->assertDatabaseCount('network_fault_events', 1);
        $this->assertSame(1, NetworkFaultEvent::where('status', 'open')->count());
    }

    public function test_analysis_command_uses_stored_data_without_contacting_scanner(): void
    {
        app()->bind(MikrotikScannerService::class, function () {
            return new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function scanForAps(MikrotikDevice $device): array
                {
                    throw new \RuntimeException('Scanner should not be contacted by fault analysis.');
                }
            };
        });

        [, , $gateway] = $this->network();
        $this->observation($gateway, [
            'mac_address' => 'AA:BB:CC:00:00:01',
            'device_category' => 'likely_ap',
            'confidence_score' => 90,
            'confidence_band' => 'High',
            'seen_count' => 3,
        ]);
        $scan = $this->scan($gateway);
        $this->detectedDevice($scan, ['mac_address' => 'AA:BB:CC:00:00:99']);

        $this->artisan('macho:analyze-faults', ['scanResult' => $scan->id])
            ->expectsOutput('Fault location intelligence analysis complete.')
            ->expectsOutput('scan_result_id: ' . $scan->id)
            ->expectsOutputToContain('Stored-data analysis only')
            ->assertExitCode(0);

        $this->assertDatabaseCount('network_fault_events', 1);
    }

    public function test_site_page_shows_open_fault_events(): void
    {
        [$user, $site, $gateway] = $this->network();
        NetworkFaultEvent::create([
            'account_id' => $user->account_id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $gateway->id,
            'status' => 'open',
            'severity' => 'medium',
            'fault_type' => 'missing_infrastructure_device',
            'suspected_scope' => 'ap_or_cpe',
            'title' => 'Stable AP/CPE candidate is missing',
            'summary' => 'A stable infrastructure observation is absent.',
            'recommendation' => 'Check this AP/CPE power, cable, and upstream connection.',
            'affected_observation_count' => 1,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('sites.show', $site))
            ->assertOk()
            ->assertSee('Fault location intelligence')
            ->assertSee('A stable infrastructure observation is absent.')
            ->assertSee('Check this AP/CPE power, cable, and upstream connection.');
    }

    public function test_secret_like_values_are_redacted_from_fault_text(): void
    {
        [, , $gateway] = $this->network();
        $run = MikrotikPullMonitoringRun::create([
            'account_id' => $gateway->account_id,
            'site_id' => $gateway->site_id,
            'mikrotik_device_id' => $gateway->id,
            'status' => 'failed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'duration_ms' => 1000,
            'error_code' => 'auth_failed',
            'error_message' => 'Auth failed with password=super-secret token=raw-token.',
            'scanner_mode' => 'real',
        ]);

        $event = app(NetworkFaultIntelligenceService::class)->analyzePullMonitoringRun($run)->first();

        $this->assertStringNotContainsString('super-secret', $event->summary);
        $this->assertStringNotContainsString('raw-token', $event->summary);
        $this->assertStringNotContainsString('super-secret', json_encode($event->evidence_json));
        $this->assertStringNotContainsString('raw-token', $event->recommendation);
    }

    private function network(string $company = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $company,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);

        $site = Site::create([
            'account_id' => $account->id,
            'name' => $company . ' Site',
            'status' => 'active',
        ]);

        $gateway = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $company . ' Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$user, $site, $gateway];
    }

    private function observation(MikrotikDevice $gateway, array $overrides = []): DeviceObservation
    {
        return DeviceObservation::create(array_merge([
            'account_id' => $gateway->account_id,
            'site_id' => $gateway->site_id,
            'mikrotik_device_id' => $gateway->id,
            'scan_result_id' => null,
            'mac_address' => 'AA:BB:CC:00:00:01',
            'ip_address' => '10.10.0.10',
            'hostname' => 'AP-East',
            'vendor' => 'TP-Link',
            'bridge_interface' => 'ether3',
            'device_category' => 'likely_ap',
            'confidence_score' => 90,
            'confidence_band' => 'High',
            'evidence_json' => [],
            'reasons_json' => [],
            'first_seen_at' => now()->subDays(2),
            'last_seen_at' => now()->subDay(),
            'seen_count' => 2,
            'source' => 'scan_result',
        ], $overrides));
    }

    private function scan(MikrotikDevice $gateway): ScanResult
    {
        return ScanResult::create([
            'account_id' => $gateway->account_id,
            'site_id' => $gateway->site_id,
            'mikrotik_device_id' => $gateway->id,
            'scan_type' => 'field_scan',
            'scan_status' => 'success',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'duration_ms' => 1000,
            'raw_summary_json' => [
                'detected_devices' => [],
            ],
        ]);
    }

    private function detectedDevice(ScanResult $scan, array $overrides = []): DetectedDevice
    {
        $record = array_merge([
            'mac_address' => 'AA:BB:CC:00:00:99',
            'bridge_interface' => 'ether2',
        ], $overrides);

        $raw = $scan->raw_summary_json;
        $raw['detected_devices'][] = [
            'mac_address' => $record['mac_address'],
            'bridge_interface' => $record['bridge_interface'],
        ];
        $scan->update(['raw_summary_json' => $raw]);

        unset($overrides['bridge_interface']);

        return DetectedDevice::create(array_merge([
            'account_id' => $scan->account_id,
            'site_id' => $scan->site_id,
            'mikrotik_device_id' => $scan->mikrotik_device_id,
            'scan_result_id' => $scan->id,
            'mac_address' => $record['mac_address'],
            'vendor' => 'Unknown',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'dhcp_ip' => '10.10.0.99',
            'dhcp_hostname' => 'visible-device',
            'arp_ip' => '10.10.0.99',
            'confidence_score' => 20,
            'device_category' => 'client_unknown',
            'first_seen_at' => $scan->finished_at,
            'last_seen_at' => $scan->finished_at,
            'ignored' => false,
        ], $overrides));
    }
}
