<?php

namespace Tests\Unit;

use App\Services\MikrotikScanParserService;
use PHPUnit\Framework\TestCase;

class MikrotikScanParserServiceTest extends TestCase
{
    public function test_parser_converts_real_read_only_output_to_free_scan_shape(): void
    {
        $parsed = (new MikrotikScanParserService())->parse($this->scannerFixture());

        $this->assertTrue($parsed['success']);
        $this->assertSame('real', $parsed['mode']);
        $this->assertSame('MACHO-Gateway-01', $parsed['gateway']['router_identity']);
        $this->assertSame('RB4011iGS+', $parsed['gateway']['board_name']);
        $this->assertSame('7.14.3', $parsed['gateway']['routeros_version']);
        $this->assertSame('AA:BB:CC:DD:EE:01', $parsed['gateway']['gateway_mac']);
        $this->assertSame(134217728, $parsed['gateway']['memory_total']);
        $this->assertSame(67108864, $parsed['gateway']['memory_free']);
        $this->assertSame(50, $parsed['gateway']['memory_used_percent']);
        $this->assertSame(2, $parsed['counts']['bridge_hosts']);
        $this->assertSame(1, $parsed['counts']['dhcp_leases']);
        $this->assertSame(1, $parsed['counts']['arp_entries']);
        $this->assertArrayHasKey('fingerprint_hash', $parsed['fingerprint']);
    }

    public function test_parser_classifies_bridge_only_network_equipment_as_a_medium_confidence_candidate_and_clients_as_clients(): void
    {
        $parsed = (new MikrotikScanParserService())->parse($this->scannerFixture());

        $this->assertCount(2, $parsed['detected_devices']);

        $likelyAp = collect($parsed['detected_devices'])->firstWhere('mac_address', 'C0:25:E9:10:11:01');
        $client = collect($parsed['detected_devices'])->firstWhere('mac_address', '3C:2E:FF:91:10:01');

        $this->assertSame('possible_ap', $likelyAp['device_category']);
        $this->assertSame(65, $likelyAp['confidence_score']);
        $this->assertContains('Seen in bridge host table', $likelyAp['detection_reasons']);
        $this->assertContains('Vendor resembles network equipment', $likelyAp['detection_reasons']);
        $this->assertContains('Connected through LAN-facing bridge port ether2', $likelyAp['detection_reasons']);
        $this->assertContains('Needs field verification before confirming as an AP.', $likelyAp['detection_warnings']);
        $this->assertTrue($likelyAp['source_bridge']);
        $this->assertFalse($likelyAp['source_dhcp']);
        $this->assertFalse($likelyAp['source_arp']);

        $this->assertSame('client', $client['device_category']);
        $this->assertSame('192.168.88.20', $client['dhcp_ip']);
        $this->assertSame('192.168.88.20', $client['arp_ip']);
        $this->assertTrue($client['source_bridge']);
        $this->assertTrue($client['source_dhcp']);
        $this->assertTrue($client['source_arp']);
    }

    public function test_parser_promotes_ew1200_style_infrastructure_hostname_without_trusting_every_dhcp_client(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['raw']['bridge_hosts']['output'] = implode("\n", [
            '0 mac-address=58:B4:BB:F1:70:9C bridge=bridge1 interface=ether3',
            '1 mac-address=1E:32:C2:21:C3:78 bridge=bridge1 interface=ether4',
        ]);
        $fixture['raw']['dhcp_leases']['output'] = implode("\n", [
            '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C host-name=EW1200-F1709C status=bound',
            '1 address=10.10.124.65 mac-address=1E:32:C2:21:C3:78 host-name=TECNO-SPARK-Go-2025 status=bound',
        ]);
        $fixture['raw']['arp']['output'] = implode("\n", [
            '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C interface=bridge1 complete=yes',
            '1 address=10.10.124.65 mac-address=1E:32:C2:21:C3:78 interface=bridge1 complete=yes',
        ]);

        $parsed = (new MikrotikScanParserService())->parse($fixture);

        $ew1200 = collect($parsed['detected_devices'])->firstWhere('mac_address', '58:B4:BB:F1:70:9C');
        $phone = collect($parsed['detected_devices'])->firstWhere('mac_address', '1E:32:C2:21:C3:78');

        $this->assertSame('Tenda', $ew1200['vendor']);
        $this->assertSame('likely_ap', $ew1200['device_category']);
        $this->assertGreaterThanOrEqual(80, $ew1200['confidence_score']);
        $this->assertContains('Hostname resembles AP, CPE, radio, or infrastructure equipment', $ew1200['detection_reasons']);
        $this->assertContains('Static-IP-like management address', $ew1200['detection_reasons']);
        $this->assertContains('Needs field verification before confirming as an AP.', $ew1200['detection_warnings']);

        $this->assertSame('client', $phone['device_category']);
        $this->assertSame(20, $phone['confidence_score']);
        $this->assertContains('Hostname resembles a phone, laptop, or client', $phone['detection_reasons']);
    }

    public function test_parser_returns_clear_failure_without_throwing(): void
    {
        $parsed = (new MikrotikScanParserService())->parse([
            'success' => false,
            'error' => 'Authentication failed. Check MikroTik username/password.',
            'stage' => 'ssh_connect',
        ]);

        $this->assertFalse($parsed['success']);
        $this->assertSame('Authentication failed. Check MikroTik username/password.', $parsed['message']);
        $this->assertSame('ssh_connect', $parsed['stage']);
    }

    public function test_parser_returns_no_bridge_hosts_diagnostic(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['raw']['bridge_hosts']['output'] = '';

        $parsed = (new MikrotikScanParserService())->parse($fixture);

        $this->assertFalse($parsed['success']);
        $this->assertSame('no_bridge_hosts', $parsed['error_code']);
        $this->assertSame('MikroTik returned no bridge hosts.', $parsed['message']);
    }

    public function test_parser_keeps_no_ap_like_devices_as_explainable_unknowns(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['raw']['bridge_hosts']['output'] = '0 mac-address=3C:2E:FF:91:10:01 bridge=bridge1 interface=wlan1';

        $parsed = (new MikrotikScanParserService())->parse($fixture);

        $this->assertTrue($parsed['success']);
        $this->assertSame('client', $parsed['detected_devices'][0]['device_category']);
    }

    public function test_realistic_fixture_scores_ap_candidates_and_explains_devices(): void
    {
        $parsed = (new MikrotikScanParserService())->parse($this->realisticFixture());

        $highConfidenceAp = collect($parsed['detected_devices'])->firstWhere('mac_address', 'C0:25:E9:10:11:01');
        $managementIpCandidate = collect($parsed['detected_devices'])->firstWhere('mac_address', '24:A4:3C:10:11:02');
        $client = collect($parsed['detected_devices'])->firstWhere('mac_address', 'A4:C3:F0:10:11:03');
        $router = collect($parsed['detected_devices'])->firstWhere('mac_address', '00:11:22:10:11:05');
        $unknown = collect($parsed['detected_devices'])->firstWhere('mac_address', '00:11:22:10:11:04');

        $this->assertTrue($parsed['success']);
        $this->assertSame('likely_ap', $highConfidenceAp['device_category']);
        $this->assertGreaterThanOrEqual(80, $highConfidenceAp['confidence_score']);
        $this->assertContains('Hostname resembles AP, CPE, radio, or infrastructure equipment', $highConfidenceAp['detection_reasons']);
        $this->assertSame('likely_ap', $managementIpCandidate['device_category']);
        $this->assertContains('ARP-visible management-looking IP without DHCP lease', $managementIpCandidate['detection_reasons']);
        $this->assertSame('client', $client['device_category']);
        $this->assertSame('router', $router['device_category']);
        $this->assertSame('unknown', $unknown['device_category']);
    }

    public function test_gateway_mac_is_not_treated_as_an_ap_candidate(): void
    {
        $parsed = (new MikrotikScanParserService())->parse($this->realisticFixture());
        $gateway = collect($parsed['detected_devices'])->firstWhere('mac_address', 'AA:BB:CC:DD:EE:01');

        $this->assertSame('router', $gateway['device_category']);
        $this->assertSame(0, $gateway['confidence_score']);
        $this->assertContains('Gateway interface MAC; not an AP candidate', $gateway['detection_reasons']);
    }

    public function test_evidence_metadata_is_serialized_with_safe_fields_only(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['evidence_schema_version'] = 1;
        $fixture['source_status'] = [
            'bridge_hosts' => [
                'status' => 'collected',
                'row_count' => 2,
                'duration_ms' => 14,
                'raw_error' => 'must not persist',
            ],
            'ip_neighbors' => [
                'status' => 'not_collected',
                'row_count' => 0,
                'duration_ms' => 0,
            ],
            'invalid_source' => ['status' => 'invalid-status'],
        ];
        $fixture['evidence'] = [
            'ip_neighbors' => [[
                'mac_address' => 'AA:BB:CC:DD:EE:02',
                'identity' => 'edge-ap',
                'board' => 'RB951Ui-2HnD',
                'password' => 'must-not-persist',
                'token' => 'must-not-persist',
            ]],
            'ppp_secrets' => [[
                'password' => 'must-not-persist',
            ]],
        ];

        $parsed = (new MikrotikScanParserService())->parse($fixture);

        $this->assertSame(1, $parsed['evidence_schema_version']);
        $this->assertSame('collected', $parsed['source_status']['bridge_hosts']['status']);
        $this->assertSame(2, $parsed['source_status']['bridge_hosts']['row_count']);
        $this->assertArrayNotHasKey('raw_error', $parsed['source_status']['bridge_hosts']);
        $this->assertArrayNotHasKey('invalid_source', $parsed['source_status']);
        $this->assertSame('edge-ap', $parsed['evidence']['ip_neighbors'][0]['identity']);
        $this->assertArrayNotHasKey('password', $parsed['evidence']['ip_neighbors'][0]);
        $this->assertArrayNotHasKey('token', $parsed['evidence']['ip_neighbors'][0]);
        $this->assertArrayNotHasKey('ppp_secrets', $parsed['evidence']);
    }

    public function test_old_scanner_payload_without_evidence_metadata_still_works(): void
    {
        $parsed = (new MikrotikScanParserService())->parse($this->scannerFixture());

        $this->assertTrue($parsed['success']);
        $this->assertNull($parsed['evidence_schema_version']);
        $this->assertSame([], $parsed['source_status']);
        $this->assertSame([], $parsed['evidence']);
        $this->assertSame([], $parsed['mac_evidence']);
        $this->assertSame('possible_ap', $parsed['detected_devices'][0]['device_category']);
        $this->assertSame(65, $parsed['detected_devices'][0]['confidence_score']);
    }

    public function test_sprint_49_metadata_does_not_change_representative_classifications(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['raw']['bridge_hosts']['output'] = implode("\n", [
            '0 mac-address=58:B4:BB:F1:70:9C bridge=bridge1 interface=ether3',
            '1 mac-address=1E:32:C2:21:C3:78 bridge=bridge1 interface=ether4',
            '2 mac-address=AA:BB:CC:DD:EE:01 bridge=bridge1 interface=ether1',
        ]);
        $fixture['raw']['dhcp_leases']['output'] = implode("\n", [
            '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C host-name=EW1200-F1709C status=bound',
            '1 address=10.10.124.65 mac-address=1E:32:C2:21:C3:78 host-name=TECNO-SPARK-Go-2025 status=bound',
        ]);
        $fixture['raw']['arp']['output'] = implode("\n", [
            '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C interface=bridge1 complete=yes',
            '1 address=10.10.124.65 mac-address=1E:32:C2:21:C3:78 interface=bridge1 complete=yes',
            '2 address=192.168.88.1 mac-address=AA:BB:CC:DD:EE:01 interface=bridge1 complete=yes',
        ]);
        $fixture['evidence_schema_version'] = 1;
        $fixture['source_status'] = [
            'hotspot_active' => ['status' => 'not_collected'],
            'ppp_active' => ['status' => 'not_collected'],
            'ip_neighbors' => ['status' => 'not_collected'],
        ];

        $parsed = (new MikrotikScanParserService())->parse($fixture);
        $devices = collect($parsed['detected_devices'])->keyBy('mac_address');

        $this->assertSame('likely_ap', $devices['58:B4:BB:F1:70:9C']['device_category']);
        $this->assertSame(95, $devices['58:B4:BB:F1:70:9C']['confidence_score']);
        $this->assertSame('client', $devices['1E:32:C2:21:C3:78']['device_category']);
        $this->assertSame(20, $devices['1E:32:C2:21:C3:78']['confidence_score']);
        $this->assertSame('router', $devices['AA:BB:CC:DD:EE:01']['device_category']);
        $this->assertSame(0, $devices['AA:BB:CC:DD:EE:01']['confidence_score']);
    }

    private function scannerFixture(): array
    {
        return [
            'success' => true,
            'duration_ms' => 1500,
            'raw' => [
                'identity' => [
                    'command' => '/system identity print',
                    'output' => 'name: MACHO-Gateway-01',
                    'error' => '',
                ],
                'resource' => [
                    'command' => '/system resource print',
                    'output' => implode("\n", [
                        'uptime: 2d4h10m',
                        'version: 7.14.3',
                        'free-memory: 64MiB',
                        'total-memory: 128MiB',
                        'cpu-load: 17%',
                        'board-name: RB4011iGS+',
                    ]),
                    'error' => '',
                ],
                'interfaces' => [
                    'command' => '/interface print terse',
                    'output' => implode("\n", [
                        '0 R name=ether1 type=ether mtu=1500 mac-address=AA:BB:CC:DD:EE:01',
                        '1 R name=bridge1 type=bridge mtu=1500 mac-address=AA:BB:CC:DD:EE:02',
                    ]),
                    'error' => '',
                ],
                'ethernet' => [
                    'command' => '/interface ethernet print terse',
                    'output' => '0 R name=ether1 default-name=ether1 mac-address=AA:BB:CC:DD:EE:01',
                    'error' => '',
                ],
                'bridge_hosts' => [
                    'command' => '/interface bridge host print terse',
                    'output' => implode("\n", [
                        '0 mac-address=C0:25:E9:10:11:01 bridge=bridge1 interface=ether2',
                        '1 mac-address=3C:2E:FF:91:10:01 bridge=bridge1 interface=wlan1',
                    ]),
                    'error' => '',
                ],
                'dhcp_leases' => [
                    'command' => '/ip dhcp-server lease print terse',
                    'output' => '0 address=192.168.88.20 mac-address=3C:2E:FF:91:10:01 host-name=samsung-phone status=bound',
                    'error' => '',
                ],
                'arp' => [
                    'command' => '/ip arp print terse',
                    'output' => '0 address=192.168.88.20 mac-address=3C:2E:FF:91:10:01 interface=bridge1 complete=yes',
                    'error' => '',
                ],
            ],
        ];
    }

    private function realisticFixture(): array
    {
        return require __DIR__ . '/../Fixtures/mikrotik_real_scan.php';
    }
}
