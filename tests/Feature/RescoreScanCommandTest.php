<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class RescoreScanCommandTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_rescore_command_uses_persisted_sprint_50_and_51_evidence(): void
    {
        $scan = $this->scanWithDetectedDevices(includeSprint51Evidence: true);
        $savedPayload = $scan->raw_summary_json;

        $this->artisan('macho:rescore-scan', ['scanResult' => $scan->id])
            ->expectsOutput('Scan result rescored.')
            ->expectsOutput('devices_updated: 3')
            ->assertExitCode(0);

        $this->assertEvidenceAwareClassifications($scan);
        $this->assertSame($savedPayload, $scan->refresh()->raw_summary_json);
        $this->assertArrayHasKey('source_status', $scan->raw_summary_json);
        $this->assertArrayHasKey('evidence', $scan->raw_summary_json);
        $this->assertArrayHasKey('mac_evidence', $scan->raw_summary_json);
        $this->assertArrayHasKey('neighbor_evidence', $scan->raw_summary_json);
        $this->assertArrayHasKey('manufacturer_evidence', $scan->raw_summary_json);

        $observation = DeviceObservation::where('mac_address', '58:B4:BB:F1:70:9C')->firstOrFail();
        $this->assertSame('unknown', $observation->device_category);
        $this->assertSame(5, $observation->confidence_score);
        $this->assertContains('PPPoE Active subscriber association (-65)', $observation->reasons_json['reasons']);
    }

    public function test_rescore_command_accepts_legacy_payload_without_additive_evidence(): void
    {
        $scan = $this->scanWithDetectedDevices(includeSprint51Evidence: false);
        $savedPayload = $scan->raw_summary_json;

        foreach (['source_status', 'evidence', 'mac_evidence', 'neighbor_evidence', 'manufacturer_evidence'] as $field) {
            $this->assertArrayNotHasKey($field, $savedPayload);
        }

        $this->artisan('macho:rescore-scan', ['scanResult' => $scan->id])
            ->expectsOutput('Scan result rescored.')
            ->expectsOutput('devices_updated: 3')
            ->assertExitCode(0);

        $this->assertLegacyClassifications($scan);
        $this->assertSame($savedPayload, $scan->refresh()->raw_summary_json);
    }

    private function scanWithDetectedDevices(bool $includeSprint51Evidence): ScanResult
    {
        $account = Account::create([
            'company_name' => 'Rescore Test ISP',
            'status' => 'trial',
        ]);
        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Rescore Test Site',
            'status' => 'active',
        ]);
        $gateway = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Rescore Test Gateway',
            'host' => '192.0.2.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        $rawDevices = $this->rawDetectedDevices();
        $payload = ['detected_devices' => $rawDevices];

        if ($includeSprint51Evidence) {
            $payload = array_merge($payload, [
                'source_status' => [
                    'ip_neighbors' => ['status' => 'collected', 'row_count' => 1, 'duration_ms' => 2],
                ],
                'evidence' => [
                    'ip_neighbors' => [[
                        'mac_address' => '58:B4:BB:F1:70:9C',
                        'identity' => 'customer-router',
                        'platform' => 'MikroTik',
                        'system_caps' => 'bridge,router',
                    ]],
                ],
                'mac_evidence' => [
                    '58:B4:BB:F1:70:9C' => [
                        'hotspot_active' => true,
                        'hotspot_host' => false,
                        'hotspot_ip_binding_types' => [],
                        'pppoe_active' => true,
                    ],
                ],
                'neighbor_evidence' => [
                    '58:B4:BB:F1:70:9C' => [
                        'identities' => ['customer-router'],
                        'platforms' => ['MikroTik'],
                        'system_caps' => ['bridge', 'router'],
                    ],
                ],
                'manufacturer_evidence' => [
                    '58:B4:BB:F1:70:9C' => [
                        'status' => 'matched',
                        'organization' => 'MikroTik',
                        'registry' => 'MA-L',
                        'prefix' => '58B4BB',
                        'prefix_length' => 24,
                        'source' => 'ieee',
                    ],
                ],
            ]);
        }

        $scan = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $gateway->id,
            'scan_type' => 'field_scan',
            'scan_status' => 'success',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'duration_ms' => 1000,
            'raw_summary_json' => $payload,
        ]);

        foreach ($rawDevices as $rawDevice) {
            DetectedDevice::create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'mikrotik_device_id' => $gateway->id,
                'scan_result_id' => $scan->id,
                'mac_address' => $rawDevice['mac_address'],
                'vendor' => 'Stale Vendor',
                'source_bridge' => $rawDevice['source_bridge'],
                'source_dhcp' => $rawDevice['source_dhcp'],
                'source_arp' => $rawDevice['source_arp'],
                'dhcp_ip' => $rawDevice['dhcp_ip'],
                'dhcp_hostname' => $rawDevice['dhcp_hostname'],
                'arp_ip' => $rawDevice['arp_ip'],
                'confidence_score' => 1,
                'device_category' => 'unknown',
                'detection_reasons' => ['Stale classification'],
                'detection_warnings' => [],
                'first_seen_at' => $scan->finished_at,
                'last_seen_at' => $scan->finished_at,
                'ignored' => false,
            ]);
        }

        return $scan;
    }

    private function rawDetectedDevices(): array
    {
        return [
            [
                'mac_address' => '58:B4:BB:F1:70:9C',
                'source_bridge' => true,
                'source_dhcp' => true,
                'source_arp' => true,
                'bridge_interface' => 'ether3',
                'is_gateway' => false,
                'dhcp_ip' => '10.10.255.254',
                'dhcp_hostname' => 'EW1200-F1709C',
                'arp_ip' => '10.10.255.254',
            ],
            [
                'mac_address' => '1E:32:C2:21:C3:78',
                'source_bridge' => true,
                'source_dhcp' => true,
                'source_arp' => true,
                'bridge_interface' => 'ether4',
                'is_gateway' => false,
                'dhcp_ip' => '10.10.124.65',
                'dhcp_hostname' => 'TECNO-SPARK-Go-2025',
                'arp_ip' => '10.10.124.65',
            ],
            [
                'mac_address' => 'AA:BB:CC:DD:EE:01',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => true,
                'bridge_interface' => 'ether1',
                'is_gateway' => true,
                'dhcp_ip' => null,
                'dhcp_hostname' => null,
                'arp_ip' => '192.168.88.1',
            ],
        ];
    }

    private function assertEvidenceAwareClassifications(ScanResult $scan): void
    {
        $devices = $scan->detectedDevices()->get()->keyBy('mac_address');

        $this->assertSame('unknown', $devices['58:B4:BB:F1:70:9C']->device_category);
        $this->assertSame(5, $devices['58:B4:BB:F1:70:9C']->confidence_score);
        $this->assertContains('Strong network-device neighbor evidence supports infrastructure (+10)', $devices['58:B4:BB:F1:70:9C']->detection_reasons);
        $this->assertContains('HotSpot Active subscriber association (-55)', $devices['58:B4:BB:F1:70:9C']->detection_reasons);
        $this->assertContains('PPPoE Active subscriber association (-65)', $devices['58:B4:BB:F1:70:9C']->detection_reasons);
        $this->assertContains('Network-device evidence and subscriber association coexist', $devices['58:B4:BB:F1:70:9C']->detection_reasons);
        $this->assertSame('client', $devices['1E:32:C2:21:C3:78']->device_category);
        $this->assertSame(20, $devices['1E:32:C2:21:C3:78']->confidence_score);
        $this->assertSame('router', $devices['AA:BB:CC:DD:EE:01']->device_category);
        $this->assertSame(0, $devices['AA:BB:CC:DD:EE:01']->confidence_score);
    }

    private function assertLegacyClassifications(ScanResult $scan): void
    {
        $devices = $scan->detectedDevices()->get()->keyBy('mac_address');

        $this->assertSame('likely_ap', $devices['58:B4:BB:F1:70:9C']->device_category);
        $this->assertSame(95, $devices['58:B4:BB:F1:70:9C']->confidence_score);
        $this->assertSame('client', $devices['1E:32:C2:21:C3:78']->device_category);
        $this->assertSame(20, $devices['1E:32:C2:21:C3:78']->confidence_score);
        $this->assertSame('router', $devices['AA:BB:CC:DD:EE:01']->device_category);
        $this->assertSame(0, $devices['AA:BB:CC:DD:EE:01']->confidence_score);
    }
}
