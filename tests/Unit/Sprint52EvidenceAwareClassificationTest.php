<?php

namespace Tests\Unit;

use App\Models\MikrotikDevice;
use App\Services\FreeScanService;
use App\Services\MikrotikScanParserService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Sprint52EvidenceAwareClassificationTest extends TestCase
{
    private MikrotikScanParserService $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new MikrotikScanParserService;
    }

    public function test_legacy_ew1200_stays_likely_ap_at_95_without_new_evidence(): void
    {
        $classified = $this->parser->classifyDetectedDevice($this->ew1200());

        $this->assertSame('likely_ap', $classified['device_category']);
        $this->assertSame(95, $classified['confidence_score']);
    }

    public function test_hotspot_active_strongly_suppresses_ew1200_without_forcing_client_role(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->ew1200(),
            ['hotspot_active' => true]
        );

        $this->assertSame('possible_ap', $classified['device_category']);
        $this->assertSame(60, $classified['confidence_score']);
        $this->assertContains('HotSpot Active subscriber association (-55)', $classified['detection_reasons']);
    }

    public function test_pppoe_active_strongly_suppresses_ew1200_without_forcing_client_role(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->ew1200(),
            ['pppoe_active' => true]
        );

        $this->assertSame('possible_ap', $classified['device_category']);
        $this->assertSame(50, $classified['confidence_score']);
        $this->assertContains('PPPoE Active subscriber association (-65)', $classified['detection_reasons']);
    }

    #[DataProvider('subscriberEvidenceProvider')]
    public function test_subscriber_evidence_uses_explicit_weights(
        array $evidence,
        int $expectedScore,
        string $expectedCategory,
        string $expectedReason
    ): void {
        $classified = $this->parser->classifyDetectedDevice($this->legacyPossibleAp(), $evidence);

        $this->assertSame($expectedScore, $classified['confidence_score']);
        $this->assertSame($expectedCategory, $classified['device_category']);
        $this->assertContains($expectedReason, $classified['detection_reasons']);
    }

    public static function subscriberEvidenceProvider(): array
    {
        return [
            'HotSpot Host is modest suppression' => [
                ['hotspot_host' => true],
                55,
                'possible_ap',
                'HotSpot Host subscriber association (-10)',
            ],
            'regular binding is weak suppression' => [
                ['hotspot_ip_binding_types' => ['regular']],
                60,
                'possible_ap',
                'HotSpot Regular IP binding subscriber association (-5)',
            ],
            'blocked binding is moderate suppression' => [
                ['hotspot_ip_binding_types' => ['blocked']],
                45,
                'unknown',
                'HotSpot Blocked IP binding subscriber association (-20)',
            ],
            'bypassed binding is neutral' => [
                ['hotspot_ip_binding_types' => ['bypassed']],
                65,
                'possible_ap',
                'HotSpot Bypassed IP binding treated as neutral (0)',
            ],
        ];
    }

    public function test_strong_neighbor_evidence_does_not_promote_a_weak_unknown_by_itself(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->weakUnknown(),
            [],
            $this->strongNeighbor()
        );

        $this->assertSame('unknown', $classified['device_category']);
        $this->assertSame(45, $classified['confidence_score']);
        $this->assertNotContains('Strong network-device neighbor evidence supports infrastructure (+10)', $classified['detection_reasons']);
    }

    public function test_strong_neighbor_evidence_modestly_strengthens_an_existing_ap_candidate(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->strongApCandidate(),
            [],
            $this->strongNeighbor()
        );

        $this->assertSame('likely_ap', $classified['device_category']);
        $this->assertSame(90, $classified['confidence_score']);
        $this->assertContains('Strong network-device neighbor evidence supports infrastructure (+10)', $classified['detection_reasons']);
    }

    public function test_network_manufacturer_alone_does_not_promote_a_weak_unknown(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->weakUnknown(),
            [],
            [],
            $this->matchedManufacturer('MikroTik SIA')
        );

        $this->assertSame('unknown', $classified['device_category']);
        $this->assertSame(45, $classified['confidence_score']);
    }

    public function test_manufacturer_and_neighbor_support_a_strong_ap_candidate_conservatively(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->strongApCandidate(),
            [],
            $this->strongNeighbor(),
            $this->matchedManufacturer('MikroTik SIA')
        );

        $this->assertSame('likely_ap', $classified['device_category']);
        $this->assertSame(95, $classified['confidence_score']);
        $this->assertContains('IEEE manufacturer MikroTik SIA supports network equipment (+5)', $classified['detection_reasons']);
    }

    public function test_pppoe_and_network_device_evidence_preserve_conflict_without_inferring_ownership(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->strongApCandidate(),
            ['pppoe_active' => true],
            $this->strongNeighbor(),
            $this->matchedManufacturer('MikroTik SIA')
        );

        $this->assertSame('unknown', $classified['device_category']);
        $this->assertSame(30, $classified['confidence_score']);
        $this->assertContains('Network-device evidence and subscriber association coexist', $classified['detection_reasons']);
        $this->assertContains('Conflicting evidence: ownership is not inferred from subscriber association.', $classified['detection_warnings']);
    }

    public function test_manufacturer_does_not_double_count_a_legacy_network_vendor_signal(): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->legacyPossibleAp(),
            [],
            [],
            $this->matchedManufacturer('TP-Link Corporation Limited')
        );

        $this->assertSame(65, $classified['confidence_score']);
        $this->assertFalse(collect($classified['detection_reasons'])->contains(
            fn (string $reason) => str_starts_with($reason, 'IEEE manufacturer')
        ));
    }

    #[DataProvider('absenceStatusProvider')]
    public function test_absent_or_unavailable_subscriber_sources_never_add_ap_points(string $status): void
    {
        $fixture = $this->parserFixture();
        $fixture['source_status'] = [
            'hotspot_active' => ['status' => $status],
            'hotspot_hosts' => ['status' => $status],
            'hotspot_ip_bindings' => ['status' => $status],
            'ppp_active' => ['status' => $status],
        ];

        $parsed = $this->parser->parse($fixture);
        $device = collect($parsed['detected_devices'])->firstWhere('mac_address', 'C0:25:E9:10:11:01');

        $this->assertSame('possible_ap', $device['device_category']);
        $this->assertSame(65, $device['confidence_score']);
    }

    public static function absenceStatusProvider(): array
    {
        return collect(['empty', 'unsupported', 'denied', 'timed_out', 'error', 'not_collected'])
            ->mapWithKeys(fn (string $status) => [$status => [$status]])
            ->all();
    }

    public function test_normal_parser_applies_normalized_subscriber_evidence(): void
    {
        $fixture = $this->parserFixture();
        $fixture['evidence'] = [
            'hotspot_active' => [[
                'mac_address' => 'c0-25-e9-10-11-01',
                'address' => '192.0.2.10',
                'server' => 'fictional-hotspot',
            ]],
        ];

        $parsed = $this->parser->parse($fixture);
        $device = collect($parsed['detected_devices'])->firstWhere('mac_address', 'C0:25:E9:10:11:01');

        $this->assertSame('unknown', $device['device_category']);
        $this->assertSame(10, $device['confidence_score']);
    }

    #[DataProvider('nonMatchedManufacturerProvider')]
    public function test_non_matched_manufacturer_statuses_are_neutral(array $manufacturerEvidence): void
    {
        $classified = $this->parser->classifyDetectedDevice(
            $this->strongApCandidate(),
            [],
            [],
            $manufacturerEvidence
        );

        $this->assertSame(80, $classified['confidence_score']);
    }

    public static function nonMatchedManufacturerProvider(): array
    {
        return [
            'locally administered' => [['status' => 'local']],
            'multicast group' => [['status' => 'multicast']],
            'unresolved' => [['status' => 'unresolved']],
            'registry unavailable' => [['status' => 'registry_unavailable']],
            'invalid' => [['status' => 'invalid']],
        ];
    }

    public function test_gateway_remains_router_zero_with_all_evidence(): void
    {
        $gateway = $this->strongApCandidate();
        $gateway['is_gateway'] = true;

        $classified = $this->parser->classifyDetectedDevice(
            $gateway,
            ['hotspot_active' => true, 'pppoe_active' => true],
            $this->strongNeighbor(),
            $this->matchedManufacturer('MikroTik SIA')
        );

        $this->assertSame('router', $classified['device_category']);
        $this->assertSame(0, $classified['confidence_score']);
    }

    public function test_known_client_remains_client_20_with_all_evidence(): void
    {
        $client = $this->strongApCandidate();
        $client['dhcp_hostname'] = 'TECNO-SPARK-Go-2025';
        $client['source_dhcp'] = true;

        $classified = $this->parser->classifyDetectedDevice(
            $client,
            ['hotspot_active' => true, 'pppoe_active' => true],
            $this->strongNeighbor(),
            $this->matchedManufacturer('MikroTik SIA')
        );

        $this->assertSame('client', $classified['device_category']);
        $this->assertSame(20, $classified['confidence_score']);
    }

    public function test_mock_mode_exercises_sprint_52_evidence_combinations_deterministically(): void
    {
        $gateway = new MikrotikDevice;
        $gateway->id = 52;

        $first = (new FreeScanService)->mockScanData($gateway);
        $second = (new FreeScanService)->mockScanData($gateway);
        $devices = collect($first['detected_devices'])->keyBy('mac_address');

        $this->assertSame($first, $second);
        $this->assertSame(['likely_ap', 95], [$devices['C0:25:E9:10:11:01']['device_category'], $devices['C0:25:E9:10:11:01']['confidence_score']]);
        $this->assertSame(['possible_ap', 53], [$devices['C0:25:E9:10:11:02']['device_category'], $devices['C0:25:E9:10:11:02']['confidence_score']]);
        $this->assertContains('HotSpot Active subscriber association (-55)', $devices['C0:25:E9:10:11:02']['detection_reasons']);
        $this->assertSame(['possible_ap', 53], [$devices['C0:25:E9:10:11:03']['device_category'], $devices['C0:25:E9:10:11:03']['confidence_score']]);
        $this->assertContains('Network-device evidence and subscriber association coexist', $devices['C0:25:E9:10:11:03']['detection_reasons']);
        $this->assertSame(['likely_ap', 95], [$devices['58:D9:D5:20:21:04']['device_category'], $devices['58:D9:D5:20:21:04']['confidence_score']]);
        $this->assertContains('HotSpot Bypassed IP binding treated as neutral (0)', $devices['58:D9:D5:20:21:04']['detection_reasons']);
        $this->assertNotContains('Network-device evidence and subscriber association coexist', $devices['58:D9:D5:20:21:04']['detection_reasons']);
        $this->assertSame(['likely_ap', 95], [$devices['58:D9:D5:20:21:05']['device_category'], $devices['58:D9:D5:20:21:05']['confidence_score']]);
        $this->assertSame('client', $devices['E8:5A:8B:33:44:03']['device_category']);
        $this->assertSame('Netgear Mock Equipment', $first['manufacturer_evidence']['E8:5A:8B:33:44:03']['organization']);
        $this->assertCount(5, $first['fingerprint']['ap_mac_snapshot']);
    }

    private function ew1200(): array
    {
        return [
            'mac_address' => '58:B4:BB:F1:70:9C',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'bridge_interface' => 'ether3',
            'dhcp_ip' => '10.10.255.254',
            'dhcp_hostname' => 'EW1200-F1709C',
            'arp_ip' => '10.10.255.254',
        ];
    }

    private function legacyPossibleAp(): array
    {
        return [
            'mac_address' => 'C0:25:E9:10:11:01',
            'source_bridge' => true,
            'bridge_interface' => 'ether2',
        ];
    }

    private function weakUnknown(): array
    {
        return [
            'mac_address' => '00:11:22:33:44:55',
            'source_bridge' => true,
            'bridge_interface' => 'ether2',
        ];
    }

    private function strongApCandidate(): array
    {
        return [
            'mac_address' => '00:11:22:33:44:66',
            'source_bridge' => true,
            'bridge_interface' => 'ether3',
            'dhcp_hostname' => 'tower-ap-01',
        ];
    }

    private function strongNeighbor(): array
    {
        return [
            'platforms' => ['MikroTik'],
            'boards' => ['RB5009UG+S+'],
            'discovered_by' => ['MNDP', 'LLDP'],
            'system_caps_enabled' => ['bridge', 'router'],
        ];
    }

    private function matchedManufacturer(string $organization): array
    {
        return [
            'status' => 'matched',
            'organization' => $organization,
            'registry' => 'MA-L',
            'prefix_length' => 24,
        ];
    }

    private function parserFixture(): array
    {
        return [
            'success' => true,
            'raw' => [
                'identity' => ['output' => 'name: fictional-gateway'],
                'resource' => ['output' => 'board-name: RB4011iGS+'],
                'interfaces' => ['output' => '0 name=ether1 mac-address=AA:BB:CC:DD:EE:01'],
                'bridge_hosts' => ['output' => '0 mac-address=C0:25:E9:10:11:01 interface=ether2'],
                'dhcp_leases' => ['output' => ''],
                'arp' => ['output' => ''],
            ],
        ];
    }
}
