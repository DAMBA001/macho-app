<?php

namespace Tests\Unit;

use App\Models\MikrotikDevice;
use App\Services\FreeScanService;
use App\Services\MacManufacturerRegistryService;
use App\Services\MikrotikScanParserService;
use App\Services\ScannerReadinessService;
use PHPUnit\Framework\TestCase;

class Sprint51NeighborManufacturerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'macho-sprint51-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_neighbor_evidence_is_sanitized_normalized_and_separate_from_subscriber_evidence(): void
    {
        $registry = $this->registryWithMaL('58B4BB', 'Mock Global Manufacturer');
        $fixture = $this->scannerFixture();
        $fixture['evidence'] = [
            'hotspot_active' => [['mac_address' => '58:B4:BB:F1:70:9C', 'address' => '10.10.255.254']],
            'ip_neighbors' => [
                [
                    'mac_address' => '58-b4-bb-f1-70-9c',
                    'address' => '10.10.255.254',
                    'identity' => 'customer-router',
                    'interface' => 'ether3',
                    'interface_name' => 'uplink',
                    'platform' => 'RouterOS',
                    'board' => 'EW1200-like-test',
                    'version' => '7.test',
                    'discovered_by' => 'lldp,mndp',
                    'system_caps' => 'bridge,router',
                    'system_caps_enabled' => 'router',
                    'running' => 'CAPsMAN',
                    'software_id' => 'must-not-persist',
                    'comment' => 'must-not-persist',
                ],
                [
                    'mac_address' => '58:B4:BB:F1:70:9C',
                    'identity' => 'alternate-advertisement',
                    'interface' => 'ether4',
                    'discovered_by' => 'cdp,lldp',
                ],
                ['mac_address' => '58:B4-BB:F1:70:9C', 'address' => '192.0.2.99'],
            ],
        ];

        $parsed = (new MikrotikScanParserService($registry))->parse($fixture);
        $neighbor = $parsed['neighbor_evidence']['58:B4:BB:F1:70:9C'];

        $this->assertTrue($parsed['mac_evidence']['58:B4:BB:F1:70:9C']['hotspot_active']);
        $this->assertSame(['alternate-advertisement', 'customer-router'], $neighbor['identities']);
        $this->assertSame(['cdp', 'lldp', 'mndp'], $neighbor['discovered_by']);
        $this->assertSame(['bridge', 'router'], $neighbor['system_caps']);
        $this->assertArrayNotHasKey('software_id', $parsed['evidence']['ip_neighbors'][0]);
        $this->assertArrayNotHasKey('comment', $parsed['evidence']['ip_neighbors'][0]);
        $this->assertArrayNotHasKey('mac_address', $parsed['evidence']['ip_neighbors'][2]);
        $this->assertSame('Mock Global Manufacturer', $parsed['manufacturer_evidence']['58:B4:BB:F1:70:9C']['organization']);
        $this->assertArrayNotHasKey('device_category', $neighbor);
        $this->assertArrayNotHasKey('device_category', $parsed['manufacturer_evidence']['58:B4:BB:F1:70:9C']);
    }

    public function test_neighbor_evidence_strengthens_existing_candidate_without_changing_protected_roles(): void
    {
        $withoutNeighbor = $this->scannerFixture();
        $withoutNeighbor['evidence'] = [];
        $withNeighbor = $withoutNeighbor;
        $withNeighbor['evidence']['ip_neighbors'] = [[
            'mac_address' => '58:B4:BB:F1:70:9C',
            'identity' => 'router-capability',
            'platform' => 'MikroTik',
            'system_caps' => 'bridge,router',
        ]];

        $parser = new MikrotikScanParserService(new MacManufacturerRegistryService($this->directory.DIRECTORY_SEPARATOR.'missing.json'));
        $without = $parser->parse($withoutNeighbor);
        $with = $parser->parse($withNeighbor);

        $withoutDevices = collect($without['detected_devices'])->keyBy('mac_address');
        $devices = collect($with['detected_devices'])->keyBy('mac_address');
        $this->assertSame(95, $withoutDevices['58:B4:BB:F1:70:9C']['confidence_score']);
        $this->assertSame('likely_ap', $devices['58:B4:BB:F1:70:9C']['device_category']);
        $this->assertSame(95, $devices['58:B4:BB:F1:70:9C']['confidence_score']);
        $this->assertContains('Strong network-device neighbor evidence supports infrastructure (+10)', $devices['58:B4:BB:F1:70:9C']['detection_reasons']);
        $this->assertSame('client', $devices['1E:32:C2:21:C3:78']['device_category']);
        $this->assertSame(20, $devices['1E:32:C2:21:C3:78']['confidence_score']);
        $this->assertSame('router', $devices['AA:BB:CC:DD:EE:01']['device_category']);
        $this->assertSame(0, $devices['AA:BB:CC:DD:EE:01']['confidence_score']);
    }

    public function test_mock_mode_contains_deterministic_neighbor_and_manufacturer_examples(): void
    {
        $device = new MikrotikDevice;
        $device->id = 51;
        $service = new FreeScanService;
        $first = $service->mockScanData($device);

        $this->assertSame($first, $service->mockScanData($device));
        $this->assertSame('collected', $first['source_status']['ip_neighbors']['status']);
        $this->assertNotEmpty($first['neighbor_evidence']);
        $this->assertSame('MA-L', $first['manufacturer_evidence']['30:40:50:60:70:80']['registry']);
        $this->assertSame('MA-M', $first['manufacturer_evidence']['20:30:40:50:60:70']['registry']);
        $this->assertSame('MA-S', $first['manufacturer_evidence']['10:20:30:40:50:60']['registry']);
        $this->assertSame(36, $first['manufacturer_evidence']['10:20:30:40:50:60']['prefix_length']);
        $this->assertSame('Mock MA-S Longest-Prefix Organization', $first['manufacturer_evidence']['10:20:30:40:50:60']['organization']);
        $this->assertSame('unresolved', $first['manufacturer_evidence']['40:50:60:70:80:90']['status']);
        $this->assertSame('local', $first['manufacturer_evidence']['02:50:00:00:00:01']['status']);
        $this->assertSame('multicast', $first['manufacturer_evidence']['01:00:5E:00:00:01']['status']);
    }

    public function test_exact_neighbor_command_is_allowed_but_extra_or_dangerous_commands_are_rejected(): void
    {
        $readiness = new ScannerReadinessService;
        $neighbor = '/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running';
        $unsafe = [
            'extra' => $neighbor.' detail',
            'chain' => $neighbor.'; /system reboot',
            'reported_firewall_bypass' => '/ip neighbor print terse; /ip firewall filter a chain=input action=accept',
            'reported_reboot_bypass' => '/ip neighbor print terse ; /system reb',
            'write' => '/ip neighbor set 0 identity=changed',
            'ppp_secret' => '/ppp secret print terse',
        ];

        $this->assertSame([], $readiness->commandSafetyFindings(['ip_neighbors' => $neighbor]));
        $this->assertCount(count($unsafe), $readiness->commandSafetyFindings($unsafe));
    }

    private function registryWithMaL(string $assignment, string $organization): MacManufacturerRegistryService
    {
        $csv = $this->directory.DIRECTORY_SEPARATOR.'mal.csv';
        $handle = fopen($csv, 'wb');
        fputcsv($handle, ['Registry', 'Assignment', 'Organization Name', 'Organization Address'], escape: '');
        fputcsv($handle, ['MA-L', $assignment, $organization, 'Discarded Postal Address'], escape: '');
        fclose($handle);

        $service = new MacManufacturerRegistryService($this->directory.DIRECTORY_SEPARATOR.'cache.json');
        $service->import(['MA-L' => $csv]);

        return $service;
    }

    private function scannerFixture(): array
    {
        return [
            'success' => true,
            'duration_ms' => 100,
            'evidence_schema_version' => 1,
            'source_status' => ['ip_neighbors' => ['status' => 'collected']],
            'raw' => [
                'identity' => ['output' => 'name: Sprint-51-Mock'],
                'resource' => ['output' => 'board-name: RB951Ui-2HnD'],
                'interfaces' => ['output' => '0 mac-address=AA:BB:CC:DD:EE:01'],
                'bridge_hosts' => ['output' => implode("\n", [
                    '0 mac-address=58:B4:BB:F1:70:9C bridge=bridge1 interface=ether3',
                    '1 mac-address=1E:32:C2:21:C3:78 bridge=bridge1 interface=ether4',
                    '2 mac-address=AA:BB:CC:DD:EE:01 bridge=bridge1 interface=ether1',
                ])],
                'dhcp_leases' => ['output' => implode("\n", [
                    '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C host-name=EW1200-F1709C status=bound',
                    '1 address=10.10.124.65 mac-address=1E:32:C2:21:C3:78 host-name=TECNO-SPARK-Go-2025 status=bound',
                ])],
                'arp' => ['output' => implode("\n", [
                    '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C interface=bridge1 complete=yes',
                    '1 address=10.10.124.65 mac-address=1E:32:C2:21:C3:78 interface=bridge1 complete=yes',
                    '2 address=192.168.88.1 mac-address=AA:BB:CC:DD:EE:01 interface=bridge1 complete=yes',
                ])],
            ],
        ];
    }
}
