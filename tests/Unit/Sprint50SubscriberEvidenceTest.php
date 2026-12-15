<?php

namespace Tests\Unit;

use App\Models\MikrotikDevice;
use App\Services\FreeScanService;
use App\Services\MikrotikScanParserService;
use App\Services\ScannerReadinessService;
use PHPUnit\Framework\TestCase;

class Sprint50SubscriberEvidenceTest extends TestCase
{
    public function test_mock_evidence_is_deterministic_private_and_contains_evidence_aware_examples(): void
    {
        $device = new MikrotikDevice;
        $device->id = 50;
        $service = new FreeScanService;

        $first = $service->mockScanData($device);
        $second = $service->mockScanData($device);
        $encoded = json_encode($first['evidence']);

        $this->assertSame($first, $second);
        $this->assertSame('collected', $first['source_status']['hotspot_active']['status']);
        $this->assertSame('collected', $first['source_status']['hotspot_hosts']['status']);
        $this->assertSame('collected', $first['source_status']['hotspot_ip_bindings']['status']);
        $this->assertSame('collected', $first['source_status']['ppp_active']['status']);
        $this->assertSame('collected', $first['source_status']['ip_neighbors']['status']);
        $this->assertSame(['regular', 'bypassed', 'blocked', 'mock-custom', 'bypassed'], array_column($first['evidence']['hotspot_ip_bindings'], 'type'));
        $this->assertTrue($first['mac_evidence']['02:50:00:00:00:01']['hotspot_active']);
        $this->assertTrue($first['mac_evidence']['02:50:00:00:00:01']['hotspot_host']);
        $this->assertTrue($first['mac_evidence']['02:50:00:00:00:01']['pppoe_active']);
        $this->assertStringNotContainsString('username', strtolower($encoded));
        $this->assertStringNotContainsString('password', strtolower($encoded));
        $this->assertStringNotContainsString('secret', strtolower($encoded));
        $this->assertStringNotContainsString('comment', strtolower($encoded));
    }

    public function test_parser_normalizes_mac_evidence_and_applies_second_privacy_allowlist(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['evidence'] = [
            'hotspot_active' => [[
                'mac_address' => '58-b4-bb-f1-70-9c',
                'address' => '192.0.2.10',
                'server' => 'hs',
                'login_by' => 'cookie',
                'user' => 'must-not-persist',
                'comment' => 'must-not-persist',
            ], [
                'mac_address' => '58:B4-BB:F1:70:9C',
                'address' => '192.0.2.99',
            ]],
            'hotspot_hosts' => [[
                'mac_address' => '58B4.BBF1.709C',
                'address' => '192.0.2.10',
                'session_state' => 'must-not-persist',
                'name' => 'must-not-persist',
            ]],
            'hotspot_ip_bindings' => [
                ['mac_address' => '58:B4:BB:F1:70:9C', 'type' => 'bypassed', 'comment' => 'must-not-persist'],
                ['mac_address' => '58:B4:BB:F1:70:9C', 'type' => 'bypassed'],
                ['mac_address' => '02:50:00:00:00:04', 'type' => 'blocked'],
                ['mac_address' => '02:50:00:00:00:06', 'type' => 'vendor-specific'],
            ],
            'ppp_active' => [
                ['service' => 'pppoe', 'caller_id' => '02-50-00-00-00-05', 'address' => '198.51.100.10', 'name' => 'must-not-persist'],
                ['service' => 'pppoe', 'caller_id' => 'not-a-mac', 'address' => '198.51.100.11'],
                ['service' => 'l2tp', 'caller_id' => '203.0.113.25', 'address' => '198.51.100.12'],
            ],
            'ppp_secrets' => [['password' => 'must-not-persist']],
        ];

        $parsed = (new MikrotikScanParserService)->parse($fixture);
        $encoded = json_encode($parsed['evidence']);

        $this->assertSame('58:B4:BB:F1:70:9C', $parsed['evidence']['hotspot_active'][0]['mac_address']);
        $this->assertArrayNotHasKey('mac_address', $parsed['evidence']['hotspot_active'][1]);
        $this->assertSame('58:B4:BB:F1:70:9C', $parsed['evidence']['hotspot_hosts'][0]['mac_address']);
        $this->assertCount(3, $parsed['evidence']['hotspot_ip_bindings']);
        $this->assertTrue($parsed['mac_evidence']['58:B4:BB:F1:70:9C']['hotspot_active']);
        $this->assertTrue($parsed['mac_evidence']['58:B4:BB:F1:70:9C']['hotspot_host']);
        $this->assertSame(['bypassed'], $parsed['mac_evidence']['58:B4:BB:F1:70:9C']['hotspot_ip_binding_types']);
        $this->assertTrue($parsed['mac_evidence']['02:50:00:00:00:05']['pppoe_active']);
        $this->assertArrayNotHasKey('not-a-mac', $parsed['mac_evidence']);
        $this->assertArrayNotHasKey('203.0.113.25', $parsed['mac_evidence']);
        $this->assertArrayNotHasKey('ppp_secrets', $parsed['evidence']);
        $this->assertStringNotContainsString('must-not-persist', $encoded);
    }

    public function test_subscriber_evidence_suppresses_ap_confidence_without_overriding_client_or_gateway_rules(): void
    {
        $fixture = $this->scannerFixture();
        $fixture['evidence'] = [
            'hotspot_active' => [['mac_address' => '58:B4:BB:F1:70:9C', 'address' => '10.10.255.254']],
            'hotspot_hosts' => [['mac_address' => '1E:32:C2:21:C3:78']],
            'hotspot_ip_bindings' => [['mac_address' => '58:B4:BB:F1:70:9C', 'type' => 'bypassed']],
            'ppp_active' => [['service' => 'pppoe', 'caller_id' => '58:B4:BB:F1:70:9C']],
        ];

        $parsed = (new MikrotikScanParserService)->parse($fixture);
        $devices = collect($parsed['detected_devices'])->keyBy('mac_address');

        $this->assertSame('unknown', $devices['58:B4:BB:F1:70:9C']['device_category']);
        $this->assertSame(0, $devices['58:B4:BB:F1:70:9C']['confidence_score']);
        $this->assertContains('HotSpot Active subscriber association (-55)', $devices['58:B4:BB:F1:70:9C']['detection_reasons']);
        $this->assertContains('PPPoE Active subscriber association (-65)', $devices['58:B4:BB:F1:70:9C']['detection_reasons']);
        $this->assertSame('client', $devices['1E:32:C2:21:C3:78']['device_category']);
        $this->assertSame(20, $devices['1E:32:C2:21:C3:78']['confidence_score']);
        $this->assertSame('router', $devices['AA:BB:CC:DD:EE:01']['device_category']);
        $this->assertSame(0, $devices['AA:BB:CC:DD:EE:01']['confidence_score']);
    }

    public function test_exact_command_security_accepts_sprint_50_commands_and_rejects_bypasses(): void
    {
        $readiness = new ScannerReadinessService;
        $approved = [
            'hotspot_active' => '/ip hotspot active print terse without-paging proplist=mac-address,address,server,login-by',
            'hotspot_hosts' => '/ip hotspot host print terse without-paging proplist=mac-address,address,to-address,server,bridge-port',
            'hotspot_ip_bindings' => '/ip hotspot ip-binding print terse without-paging proplist=mac-address,address,to-address,server,type,disabled',
            'ppp_active' => '/ppp active print terse without-paging proplist=caller-id,address,service',
        ];
        $unsafe = [
            'reported_firewall_bypass' => '/ip neighbor print terse; /ip firewall filter a chain=input action=accept',
            'reported_reboot_bypass' => '/ip neighbor print terse ; /system reb',
            'extra_argument' => $approved['ppp_active'].' detail',
            'trailing_command' => $approved['hotspot_active'].'; /system reboot',
            'ppp_secret' => '/ppp secret print terse',
        ];

        $this->assertSame([], $readiness->commandSafetyFindings($approved));
        $this->assertCount(count($unsafe), $readiness->commandSafetyFindings($unsafe));
    }

    private function scannerFixture(): array
    {
        return [
            'success' => true,
            'duration_ms' => 100,
            'evidence_schema_version' => 1,
            'source_status' => [
                'hotspot_active' => ['status' => 'collected'],
                'hotspot_hosts' => ['status' => 'collected'],
                'hotspot_ip_bindings' => ['status' => 'collected'],
                'ppp_active' => ['status' => 'collected'],
                'ip_neighbors' => ['status' => 'not_collected'],
            ],
            'raw' => [
                'identity' => ['output' => 'name: Sprint-50-Mock'],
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
