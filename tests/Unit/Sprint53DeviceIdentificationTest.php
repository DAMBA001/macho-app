<?php

namespace Tests\Unit;

use App\Services\DeviceIdentityService;
use App\Services\MikrotikScanParserService;
use PHPUnit\Framework\TestCase;

class Sprint53DeviceIdentificationTest extends TestCase
{
    public function test_gateway_identity_is_separated_from_role_and_ownership(): void
    {
        $service = new DeviceIdentityService();
        $identity = $service->identify([
            'is_gateway' => true,
            'device_category' => 'router',
            'mac_address' => 'AA:BB:CC:DD:EE:01',
        ], [], ['platforms' => ['MikroTik'], 'identities' => ['gw'], 'discovered_by' => ['mndp']], []);

        $this->assertSame('mikrotik_router', $identity['device_type']);
        $this->assertSame('gateway', $identity['network_role']);
        $this->assertSame('isp_owned_candidate', $identity['ownership_confidence']);
        $this->assertSame('high', $identity['identification_confidence']);
    }

    public function test_client_device_is_not_treated_as_infrastructure(): void
    {
        $parser = new MikrotikScanParserService();
        $device = $parser->classifyDetectedDevice([
            'mac_address' => '3C:2E:FF:91:10:01',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'dhcp_hostname' => 'samsung-phone',
            'dhcp_ip' => '192.168.88.20',
            'arp_ip' => '192.168.88.20',
        ]);

        $this->assertSame('client', $device['device_category']);
        $this->assertSame('client_device', $device['device_type']);
        $this->assertSame('endpoint_client', $device['network_role']);
        $this->assertNotSame('isp_owned_candidate', $device['ownership_confidence']);
    }

    public function test_subscriber_associated_mikrotik_neighbor_is_not_marked_isp_owned(): void
    {
        $parser = new MikrotikScanParserService();
        $device = $parser->classifyDetectedDevice([
            'mac_address' => '00:11:22:33:44:66',
            'source_bridge' => true,
            'bridge_interface' => 'ether3',
            'dhcp_hostname' => 'tower-ap-01',
        ], ['pppoe_active' => true], [
            'platforms' => ['MikroTik'],
            'boards' => ['RB5009UG+S+'],
            'discovered_by' => ['MNDP', 'LLDP'],
            'system_caps_enabled' => ['bridge', 'router'],
        ], [
            'status' => 'matched',
            'organization' => 'MikroTik',
            'registry' => 'MA-L',
        ]);

        $this->assertSame('mikrotik_router', $device['device_type']);
        $this->assertSame('subscriber_associated_network_device', $device['network_role']);
        $this->assertSame('subscriber_associated', $device['ownership_confidence']);
        $this->assertContains('Subscriber association evidence present; ownership not proven as ISP infrastructure.', $device['identity_signals']);
    }

    public function test_manufacturer_alone_does_not_become_role_or_ownership(): void
    {
        $service = new DeviceIdentityService();
        $identity = $service->identify([
            'mac_address' => '00:11:22:33:44:55',
            'source_bridge' => true,
            'bridge_interface' => 'ether2',
            'device_category' => 'unknown',
        ], [], [], ['status' => 'matched', 'organization' => 'MikroTik']);

        $this->assertSame('unknown_network_device', $identity['device_type']);
        $this->assertSame('unknown_network_device', $identity['network_role']);
        $this->assertSame('unknown', $identity['ownership_confidence']);
    }

    public function test_parser_attaches_identity_fields(): void
    {
        $parser = new MikrotikScanParserService();
        $parsed = $parser->parse([
            'success' => true,
            'raw' => [
                'identity' => ['output' => 'name: gw'],
                'resource' => ['output' => 'board-name: RB4011iGS+'],
                'interfaces' => ['output' => '0 name=ether1 mac-address=AA:BB:CC:DD:EE:01'],
                'bridge_hosts' => ['output' => "0 mac-address=58:B4:BB:F1:70:9C interface=ether3\n1 mac-address=AA:BB:CC:DD:EE:01 interface=ether1"],
                'dhcp_leases' => ['output' => '0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C host-name=EW1200-F1709C status=bound'],
                'arp' => ['output' => "0 address=10.10.255.254 mac-address=58:B4:BB:F1:70:9C interface=bridge1 complete=yes\n1 address=192.168.88.1 mac-address=AA:BB:CC:DD:EE:01 interface=bridge1 complete=yes"],
            ],
            'evidence' => [],
        ]);

        $device = collect($parsed['detected_devices'])->firstWhere('mac_address', '58:B4:BB:F1:70:9C');
        $this->assertSame('access_point_candidate', $device['device_type']);
        $this->assertSame('isp_infrastructure_candidate', $device['network_role']);
        $this->assertSame('unknown', $device['ownership_confidence']);
        $this->assertContains($device['identification_confidence'], ['medium', 'high', 'low', 'unknown']);
    }
}
