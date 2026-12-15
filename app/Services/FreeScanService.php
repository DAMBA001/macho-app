<?php

namespace App\Services;

use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\FreeScanAttempt;
use App\Models\GatewayHealth;
use App\Models\MikrotikDevice;
use App\Models\MikrotikFingerprint;
use App\Models\ScanResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FreeScanService
{
    public function run(Request $request, MikrotikDevice $device): array
    {
        return $this->runScan($request, $device, true, 'free_scan');
    }

    public function runFieldTrial(Request $request, MikrotikDevice $device): array
    {
        return $this->runScan($request, $device, false, 'field_scan');
    }

    public function runScheduledPull(Request $request, MikrotikDevice $device): array
    {
        return $this->runScan($request, $device, false, 'scheduled_pull');
    }

    private function runScan(Request $request, MikrotikDevice $device, bool $enforceFreeScanLimit, string $scanType): array
    {
        $mode = config('services.mikrotik.scanner_mode', 'mock');

        if ($mode === 'mock') {
            $scanData = $this->mockScanData($device);
        } else {
            $scanData = app(MikrotikScannerService::class)->scanForAps($device);

            if (! ($scanData['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => $scanData['message'] ?? 'Real MikroTik scanner failed. Check connection settings and try again.',
                    'safe_message' => $scanData['safe_message'] ?? $scanData['message'] ?? null,
                    'error_code' => $scanData['error_code'] ?? 'scanner_failed',
                    'stage' => $scanData['stage'] ?? 'scanner',
                    'technical_hint' => $scanData['technical_hint'] ?? null,
                    'process_exit_code' => $scanData['process_exit_code'] ?? null,
                    'stdout_length' => $scanData['stdout_length'] ?? null,
                    'stderr_length' => $scanData['stderr_length'] ?? null,
                    'safe_stderr_excerpt' => $scanData['safe_stderr_excerpt'] ?? null,
                ];
            }
        }

        return DB::transaction(function () use ($request, $device, $scanData, $mode, $enforceFreeScanLimit, $scanType) {
            $gatewayMac = $scanData['fingerprint']['gateway_mac'];
            $fingerprintHash = $scanData['fingerprint']['fingerprint_hash'];

            $fingerprint = MikrotikFingerprint::where('gateway_mac', $gatewayMac)
                ->lockForUpdate()
                ->first();

            if ($enforceFreeScanLimit && $fingerprint && $fingerprint->free_scan_used) {
                FreeScanAttempt::create([
                    'account_id' => $device->account_id,
                    'site_id' => $device->site_id,
                    'mikrotik_device_id' => $device->id,
                    'mikrotik_fingerprint_id' => $fingerprint->id,
                    'gateway_mac' => $gatewayMac,
                    'fingerprint_hash' => $fingerprintHash,
                    'allowed' => false,
                    'block_reason' => 'free_scan_already_used',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'scan_summary_json' => [
                        'message' => 'This MikroTik has already used its free scan.',
                    ],
                ]);

                $event = Event::log(
                    $device->account_id,
                    $device->site_id,
                    'free_scan_blocked',
                    'warning',
                    'AP scan blocked',
                    'This MikroTik has already used its free scan.',
                    $device->id,
                    'MikrotikDevice',
                    $device->id
                );

                app(AlertService::class)->createFromEvent($event);

                return [
                    'success' => false,
                    'message' => 'This MikroTik has already used its free scan. Subscribe to continue monitoring.',
                    'alert_created' => true,
                ];
            }

            if (! $fingerprint) {
                $fingerprint = MikrotikFingerprint::create([
                    'gateway_mac' => $gatewayMac,
                    'fingerprint_hash' => $fingerprintHash,
                    'router_identity' => $scanData['gateway']['router_identity'],
                    'board_name' => $scanData['gateway']['board_name'],
                    'routeros_version' => $scanData['gateway']['routeros_version'],
                    'interface_macs_json' => $scanData['fingerprint']['interface_macs'],
                    'ap_mac_snapshot_json' => $scanData['fingerprint']['ap_mac_snapshot'],
                    'first_account_id' => $device->account_id,
                    'first_site_id' => $device->site_id,
                    'first_mikrotik_device_id' => $device->id,
                    'free_scan_used' => false,
                    'last_seen_at' => now(),
                    'status' => 'active',
                ]);
            } else {
                $fingerprint->update([
                    'fingerprint_hash' => $fingerprintHash,
                    'router_identity' => $scanData['gateway']['router_identity'],
                    'board_name' => $scanData['gateway']['board_name'],
                    'routeros_version' => $scanData['gateway']['routeros_version'],
                    'interface_macs_json' => $scanData['fingerprint']['interface_macs'],
                    'ap_mac_snapshot_json' => $scanData['fingerprint']['ap_mac_snapshot'],
                    'last_seen_at' => now(),
                ]);
            }

            $scanResult = ScanResult::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'scan_type' => $scanType,
                'scan_status' => 'success',
                'started_at' => now(),
                'finished_at' => now(),
                'duration_ms' => $scanData['duration_ms'],
                'raw_summary_json' => $scanData,
            ]);

            GatewayHealth::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'scan_result_id' => $scanResult->id,
                'status' => 'online',
                'cpu_usage_percent' => $scanData['gateway']['cpu_usage_percent'],
                'memory_total' => $scanData['gateway']['memory_total'],
                'memory_free' => $scanData['gateway']['memory_free'],
                'memory_used_percent' => $scanData['gateway']['memory_used_percent'],
                'uptime' => $scanData['gateway']['uptime'],
                'routeros_version' => $scanData['gateway']['routeros_version'],
                'board_name' => $scanData['gateway']['board_name'],
                'router_identity' => $scanData['gateway']['router_identity'],
                'dhcp_lease_count' => $scanData['counts']['dhcp_leases'],
                'arp_count' => $scanData['counts']['arp_entries'],
                'interface_count' => count($scanData['gateway']['interface_macs']),
            ]);

            foreach ($scanData['detected_devices'] as $detectedDevice) {
                DetectedDevice::create([
                    'account_id' => $device->account_id,
                    'site_id' => $device->site_id,
                    'mikrotik_device_id' => $device->id,
                    'scan_result_id' => $scanResult->id,
                    'mac_address' => $detectedDevice['mac_address'],
                    'vendor' => $detectedDevice['vendor'],
                    'source_bridge' => $detectedDevice['source_bridge'],
                    'source_dhcp' => $detectedDevice['source_dhcp'],
                    'source_arp' => $detectedDevice['source_arp'],
                    'dhcp_ip' => $detectedDevice['dhcp_ip'],
                    'dhcp_hostname' => $detectedDevice['dhcp_hostname'],
                    'arp_ip' => $detectedDevice['arp_ip'],
                    'confidence_score' => $detectedDevice['confidence_score'],
                    'device_category' => $detectedDevice['device_category'],
                    'detection_reasons' => $detectedDevice['detection_reasons'] ?? [],
                    'detection_warnings' => $detectedDevice['detection_warnings'] ?? [],
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                    'ignored' => false,
                ]);
            }

            app(DeviceObservationService::class)->ingestScanResult($scanResult);

            $fingerprint->update([
                'free_scan_used' => true,
                'free_scan_used_at' => now(),
                'last_seen_at' => now(),
            ]);

            FreeScanAttempt::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'mikrotik_fingerprint_id' => $fingerprint->id,
                'gateway_mac' => $gatewayMac,
                'fingerprint_hash' => $fingerprintHash,
                'allowed' => true,
                'block_reason' => null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'scan_summary_json' => [
                    'gateway' => $scanData['gateway'],
                    'counts' => $scanData['counts'],
                    'detected_devices_count' => count($scanData['detected_devices']),
                ],
            ]);

            $device->update([
                'status' => 'online',
                'routeros_version' => $scanData['gateway']['routeros_version'],
                'board_name' => $scanData['gateway']['board_name'],
                'router_identity' => $scanData['gateway']['router_identity'],
                'gateway_mac' => $gatewayMac,
                'last_seen_at' => now(),
                'last_scan_at' => now(),
            ]);

            app(FaultDetectionService::class)->detectForScan($scanResult);
            app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scanResult);

            Event::log(
                $device->account_id,
                $device->site_id,
                'ap_scan_completed',
                'info',
                'AP scan completed',
                'Scan detected '.count($scanData['detected_devices']).' devices from '.$device->name.'.',
                $device->id,
                'ScanResult',
                $scanResult->id
            );

            return [
                'success' => true,
                'message' => $scanType === 'field_scan'
                    ? ($mode === 'mock'
                        ? 'AP scan completed successfully. Mock MikroTik data was saved.'
                        : 'AP scan completed successfully. Real MikroTik read-only data was saved.')
                    : ($mode === 'mock'
                        ? 'Free scan completed successfully. Mock MikroTik data was saved.'
                        : 'Free scan completed successfully. Real MikroTik read-only data was saved.'),
                'scan_result_id' => $scanResult->id,
            ];
        });
    }

    public function mockScanData(MikrotikDevice $device): array
    {
        $lastHex = strtoupper(str_pad(dechex($device->id), 2, '0', STR_PAD_LEFT));

        $gatewayMac = "AA:BB:CC:DD:EE:$lastHex";

        $interfaceMacs = [
            $gatewayMac,
            "AA:BB:CC:DD:EF:$lastHex",
        ];

        $apMacs = [
            'C0:25:E9:10:11:01',
            'C0:25:E9:10:11:02',
            'C0:25:E9:10:11:03',
            '58:D9:D5:20:21:04',
            '58:D9:D5:20:21:05',
        ];

        $clientMacs = [
            '3C:2E:FF:91:10:01',
            'A4:C3:F0:22:19:02',
            'E8:5A:8B:33:44:03',
        ];

        $detectedDevices = [
            [
                'mac_address' => $apMacs[0],
                'vendor' => 'TP-Link',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => true,
                'bridge_interface' => 'ether2',
                'is_gateway' => false,
                'dhcp_ip' => null,
                'dhcp_hostname' => null,
                'arp_ip' => '192.0.2.254',
                'confidence_score' => 90,
                'device_category' => 'likely_ap',
            ],
            [
                'mac_address' => $apMacs[1],
                'vendor' => 'TP-Link',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => true,
                'bridge_interface' => 'ether3',
                'is_gateway' => false,
                'dhcp_ip' => null,
                'dhcp_hostname' => null,
                'arp_ip' => '192.0.2.253',
                'confidence_score' => 88,
                'device_category' => 'likely_ap',
            ],
            [
                'mac_address' => $apMacs[2],
                'vendor' => 'TP-Link',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => true,
                'bridge_interface' => 'ether4',
                'is_gateway' => false,
                'dhcp_ip' => null,
                'dhcp_hostname' => null,
                'arp_ip' => '198.51.100.254',
                'confidence_score' => 86,
                'device_category' => 'likely_ap',
            ],
            [
                'mac_address' => $apMacs[3],
                'vendor' => 'Tenda',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => true,
                'bridge_interface' => 'ether5',
                'is_gateway' => false,
                'dhcp_ip' => null,
                'dhcp_hostname' => null,
                'arp_ip' => '198.51.100.253',
                'confidence_score' => 82,
                'device_category' => 'likely_ap',
            ],
            [
                'mac_address' => $apMacs[4],
                'vendor' => 'Tenda',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => true,
                'bridge_interface' => 'ether6',
                'is_gateway' => false,
                'dhcp_ip' => null,
                'dhcp_hostname' => null,
                'arp_ip' => '203.0.113.254',
                'confidence_score' => 80,
                'device_category' => 'likely_ap',
            ],
            [
                'mac_address' => $clientMacs[0],
                'vendor' => 'Samsung',
                'source_bridge' => true,
                'source_dhcp' => true,
                'source_arp' => true,
                'dhcp_ip' => '192.168.88.20',
                'dhcp_hostname' => 'samsung-phone',
                'arp_ip' => '192.168.88.20',
                'confidence_score' => 20,
                'device_category' => 'client_unknown',
            ],
            [
                'mac_address' => $clientMacs[1],
                'vendor' => 'Apple',
                'source_bridge' => true,
                'source_dhcp' => true,
                'source_arp' => true,
                'dhcp_ip' => '192.168.88.21',
                'dhcp_hostname' => 'iphone',
                'arp_ip' => '192.168.88.21',
                'confidence_score' => 15,
                'device_category' => 'client_unknown',
            ],
            [
                'mac_address' => $clientMacs[2],
                'vendor' => 'HP',
                'source_bridge' => true,
                'source_dhcp' => true,
                'source_arp' => true,
                'dhcp_ip' => '192.168.88.22',
                'dhcp_hostname' => 'hp-laptop',
                'arp_ip' => '192.168.88.22',
                'confidence_score' => 10,
                'device_category' => 'client_unknown',
            ],
        ];

        $subscriberEvidence = [
            'hotspot_active' => [[
                'mac_address' => '02:50:00:00:00:01',
                'address' => '192.0.2.10',
                'server' => 'mock-hotspot',
                'login_by' => 'cookie',
            ], [
                'mac_address' => $apMacs[1],
                'address' => '192.0.2.253',
                'server' => 'mock-hotspot',
                'login_by' => 'mac',
            ]],
            'hotspot_hosts' => [
                [
                    'mac_address' => '02:50:00:00:00:01',
                    'address' => '192.0.2.10',
                    'to_address' => '192.0.2.10',
                    'server' => 'mock-hotspot',
                    'bridge_port' => 'mock-port-1',
                ],
                [
                    'mac_address' => '02:50:00:00:00:02',
                    'address' => '192.0.2.11',
                    'to_address' => '192.0.2.11',
                    'server' => 'mock-hotspot',
                    'bridge_port' => 'mock-port-2',
                ],
            ],
            'hotspot_ip_bindings' => [
                [
                    'mac_address' => '02:50:00:00:00:03',
                    'address' => '192.0.2.12',
                    'to_address' => '192.0.2.12',
                    'server' => 'mock-hotspot',
                    'type' => 'regular',
                    'disabled' => 'false',
                ],
                [
                    'mac_address' => '02:50:00:00:00:01',
                    'address' => '192.0.2.10',
                    'to_address' => '192.0.2.10',
                    'server' => 'mock-hotspot',
                    'type' => 'bypassed',
                    'disabled' => 'false',
                ],
                [
                    'mac_address' => '02:50:00:00:00:04',
                    'address' => '192.0.2.13',
                    'to_address' => '192.0.2.13',
                    'server' => 'mock-hotspot',
                    'type' => 'blocked',
                    'disabled' => 'false',
                ],
                [
                    'mac_address' => '02:50:00:00:00:06',
                    'address' => '192.0.2.14',
                    'to_address' => '192.0.2.14',
                    'server' => 'mock-hotspot',
                    'type' => 'mock-custom',
                    'disabled' => 'true',
                ],
                [
                    'mac_address' => $apMacs[3],
                    'address' => '198.51.100.253',
                    'to_address' => '198.51.100.253',
                    'server' => 'mock-hotspot',
                    'type' => 'bypassed',
                    'disabled' => 'false',
                ],
            ],
            'ppp_active' => [
                [
                    'service' => 'pppoe',
                    'caller_id' => '02:50:00:00:00:01',
                    'address' => '198.51.100.10',
                ],
                [
                    'service' => 'pppoe',
                    'caller_id' => '02:50:00:00:00:05',
                    'address' => '198.51.100.11',
                ],
                [
                    'service' => 'l2tp',
                    'caller_id' => '203.0.113.25',
                    'address' => '198.51.100.12',
                ],
                [
                    'service' => 'pppoe',
                    'caller_id' => $apMacs[2],
                    'address' => '198.51.100.254',
                ],
            ],
            'ip_neighbors' => [
                [
                    'mac_address' => '10:20:30:40:50:60',
                    'address' => '192.0.2.21',
                    'identity' => 'mock-routeros-neighbor',
                    'interface' => 'ether3',
                    'interface_name' => 'mock-uplink',
                    'platform' => 'MikroTik',
                    'board' => 'MockBoard-51',
                    'version' => '7.mock',
                    'discovered_by' => 'lldp,mndp',
                    'system_caps' => 'bridge,router',
                    'system_caps_enabled' => 'bridge,router',
                    'running' => 'CAPsMAN',
                ],
                [
                    'mac_address' => '10:20:30:40:50:60',
                    'address' => '192.0.2.21',
                    'identity' => 'mock-routeros-neighbor',
                    'interface' => 'ether3',
                    'platform' => 'MikroTik',
                    'board' => 'MockBoard-51',
                    'version' => '7.mock',
                    'discovered_by' => 'lldp',
                    'system_caps' => 'bridge,router',
                    'system_caps_enabled' => 'router',
                ],
                [
                    'mac_address' => '20:30:40:50:60:70',
                    'identity' => 'mock-lldp-switch',
                    'interface' => 'ether4',
                    'interface_name' => 'mock-port-24',
                    'platform' => 'MockSwitchOS',
                    'discovered_by' => 'lldp',
                    'system_caps' => 'bridge',
                    'system_caps_enabled' => 'bridge',
                ],
                [
                    'identity' => 'mock-malformed-mac-omitted',
                    'interface' => 'ether5',
                    'platform' => 'MockUnknown',
                ],
                ['mac_address' => '30:40:50:60:70:80', 'identity' => 'mock-ma-l-neighbor', 'interface' => 'ether6', 'discovered_by' => 'lldp'],
                ['mac_address' => '40:50:60:70:80:90', 'identity' => 'mock-unknown-neighbor', 'interface' => 'ether7', 'discovered_by' => 'lldp'],
                ['mac_address' => '01:00:5E:00:00:01', 'identity' => 'mock-group-address', 'interface' => 'ether8', 'discovered_by' => 'lldp'],
                [
                    'mac_address' => $apMacs[2],
                    'address' => '198.51.100.254',
                    'identity' => 'mock-subscriber-router',
                    'interface' => 'ether4',
                    'platform' => 'MikroTik',
                    'board' => 'Mock-RouterBoard-PPPoE',
                    'discovered_by' => 'lldp,mndp',
                    'system_caps' => 'bridge,router',
                    'system_caps_enabled' => 'bridge,router',
                ],
                [
                    'mac_address' => $apMacs[4],
                    'address' => '203.0.113.254',
                    'identity' => 'mock-infrastructure-neighbor',
                    'interface' => 'ether6',
                    'platform' => 'MikroTik',
                    'board' => 'Mock-RouterBoard-Infrastructure',
                    'discovered_by' => 'lldp,mndp',
                    'system_caps' => 'bridge,router',
                    'system_caps_enabled' => 'bridge,router',
                ],
            ],
        ];

        $macEvidence = [
            '02:50:00:00:00:01' => [
                'hotspot_active' => true,
                'hotspot_host' => true,
                'hotspot_ip_binding_types' => ['bypassed'],
                'pppoe_active' => true,
            ],
            '02:50:00:00:00:02' => [
                'hotspot_active' => false,
                'hotspot_host' => true,
                'hotspot_ip_binding_types' => [],
                'pppoe_active' => false,
            ],
            '02:50:00:00:00:03' => [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => ['regular'],
                'pppoe_active' => false,
            ],
            '02:50:00:00:00:04' => [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => ['blocked'],
                'pppoe_active' => false,
            ],
            '02:50:00:00:00:05' => [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => [],
                'pppoe_active' => true,
            ],
            '02:50:00:00:00:06' => [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => ['mock-custom'],
                'pppoe_active' => false,
            ],
            $apMacs[1] => [
                'hotspot_active' => true,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => [],
                'pppoe_active' => false,
            ],
            $apMacs[2] => [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => [],
                'pppoe_active' => true,
            ],
            $apMacs[3] => [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => ['bypassed'],
                'pppoe_active' => false,
            ],
        ];

        $neighborEvidence = [
            '10:20:30:40:50:60' => [
                'addresses' => ['192.0.2.21'],
                'identities' => ['mock-routeros-neighbor'],
                'interfaces' => ['ether3'],
                'interface_names' => ['mock-uplink'],
                'platforms' => ['MikroTik'],
                'boards' => ['MockBoard-51'],
                'versions' => ['7.mock'],
                'discovered_by' => ['lldp', 'mndp'],
                'system_caps' => ['bridge', 'router'],
                'system_caps_enabled' => ['bridge', 'router'],
                'running' => ['CAPsMAN'],
            ],
            '20:30:40:50:60:70' => [
                'identities' => ['mock-lldp-switch'],
                'interfaces' => ['ether4'],
                'interface_names' => ['mock-port-24'],
                'platforms' => ['MockSwitchOS'],
                'discovered_by' => ['lldp'],
                'system_caps' => ['bridge'],
                'system_caps_enabled' => ['bridge'],
            ],
            '30:40:50:60:70:80' => ['identities' => ['mock-ma-l-neighbor'], 'interfaces' => ['ether6'], 'discovered_by' => ['lldp']],
            '40:50:60:70:80:90' => ['identities' => ['mock-unknown-neighbor'], 'interfaces' => ['ether7'], 'discovered_by' => ['lldp']],
            '01:00:5E:00:00:01' => ['identities' => ['mock-group-address'], 'interfaces' => ['ether8'], 'discovered_by' => ['lldp']],
            $apMacs[2] => [
                'addresses' => ['198.51.100.254'],
                'identities' => ['mock-subscriber-router'],
                'interfaces' => ['ether4'],
                'platforms' => ['MikroTik'],
                'boards' => ['Mock-RouterBoard-PPPoE'],
                'discovered_by' => ['lldp', 'mndp'],
                'system_caps' => ['bridge', 'router'],
                'system_caps_enabled' => ['bridge', 'router'],
            ],
            $apMacs[4] => [
                'addresses' => ['203.0.113.254'],
                'identities' => ['mock-infrastructure-neighbor'],
                'interfaces' => ['ether6'],
                'platforms' => ['MikroTik'],
                'boards' => ['Mock-RouterBoard-Infrastructure'],
                'discovered_by' => ['lldp', 'mndp'],
                'system_caps' => ['bridge', 'router'],
                'system_caps_enabled' => ['bridge', 'router'],
            ],
        ];

        $manufacturerEvidence = [
            '10:20:30:40:50:60' => ['status' => 'matched', 'organization' => 'Mock MA-S Longest-Prefix Organization', 'registry' => 'MA-S', 'prefix' => '102030405', 'prefix_length' => 36, 'source' => 'ieee'],
            '20:30:40:50:60:70' => ['status' => 'matched', 'organization' => 'Mock MA-M Organization', 'registry' => 'MA-M', 'prefix' => '2030405', 'prefix_length' => 28, 'source' => 'ieee'],
            '30:40:50:60:70:80' => ['status' => 'matched', 'organization' => 'Mock MA-L Organization', 'registry' => 'MA-L', 'prefix' => '304050', 'prefix_length' => 24, 'source' => 'ieee'],
            '40:50:60:70:80:90' => ['status' => 'unresolved'],
            '02:50:00:00:00:01' => ['status' => 'local'],
            '01:00:5E:00:00:01' => ['status' => 'multicast'],
            $clientMacs[2] => ['status' => 'matched', 'organization' => 'Netgear Mock Equipment', 'registry' => 'MA-L', 'prefix' => 'E85A8B', 'prefix_length' => 24, 'source' => 'ieee'],
        ];

        $classifier = new MikrotikScanParserService;
        $detectedDevices = collect($detectedDevices)
            ->map(fn (array $candidate): array => $classifier->classifyDetectedDevice(
                $candidate,
                $macEvidence[$candidate['mac_address']] ?? [],
                $neighborEvidence[$candidate['mac_address']] ?? [],
                $manufacturerEvidence[$candidate['mac_address']] ?? []
            ))
            ->values()
            ->all();

        $classifiedApMacs = collect($detectedDevices)
            ->whereIn('device_category', ['likely_ap', 'possible_ap'])
            ->pluck('mac_address')
            ->values()
            ->all();

        return [
            'success' => true,
            'mode' => 'mock',
            'duration_ms' => 1250,
            'evidence_schema_version' => 1,
            'source_status' => [
                'resource' => ['status' => 'collected', 'row_count' => 1, 'duration_ms' => 0],
                'interfaces' => ['status' => 'collected', 'row_count' => count($interfaceMacs), 'duration_ms' => 0],
                'bridges' => ['status' => 'not_collected', 'row_count' => 0, 'duration_ms' => 0],
                'bridge_ports' => ['status' => 'not_collected', 'row_count' => 0, 'duration_ms' => 0],
                'bridge_hosts' => ['status' => 'collected', 'row_count' => count($detectedDevices), 'duration_ms' => 0],
                'ip_addresses' => ['status' => 'not_collected', 'row_count' => 0, 'duration_ms' => 0],
                'arp_entries' => ['status' => 'collected', 'row_count' => count($detectedDevices), 'duration_ms' => 0],
                'dhcp_leases' => ['status' => 'collected', 'row_count' => count($clientMacs), 'duration_ms' => 0],
                'identity' => ['status' => 'collected', 'row_count' => 1, 'duration_ms' => 0],
                'hotspot_active' => ['status' => 'collected', 'row_count' => count($subscriberEvidence['hotspot_active']), 'duration_ms' => 0],
                'hotspot_hosts' => ['status' => 'collected', 'row_count' => count($subscriberEvidence['hotspot_hosts']), 'duration_ms' => 0],
                'hotspot_ip_bindings' => ['status' => 'collected', 'row_count' => count($subscriberEvidence['hotspot_ip_bindings']), 'duration_ms' => 0],
                'ppp_active' => ['status' => 'collected', 'row_count' => count($subscriberEvidence['ppp_active']), 'duration_ms' => 0],
                'ip_neighbors' => ['status' => 'collected', 'row_count' => count($subscriberEvidence['ip_neighbors']), 'duration_ms' => 0],
            ],
            'evidence' => $subscriberEvidence,
            'mac_evidence' => $macEvidence,
            'neighbor_evidence' => $neighborEvidence,
            'manufacturer_evidence' => $manufacturerEvidence,
            'gateway' => [
                'router_identity' => 'Mock-MikroTik-Gateway-'.$device->id,
                'board_name' => 'RB951Ui-2HnD',
                'routeros_version' => '6.49.10',
                'gateway_mac' => $gatewayMac,
                'interface_macs' => $interfaceMacs,
                'uptime' => '5d12h30m',
                'cpu_usage_percent' => 31,
                'memory_total' => 134217728,
                'memory_free' => 67108864,
                'memory_used_percent' => 50,
            ],
            'counts' => [
                'bridge_hosts' => 8,
                'dhcp_leases' => 3,
                'arp_entries' => count($detectedDevices),
            ],
            'fingerprint' => [
                'gateway_mac' => $gatewayMac,
                'fingerprint_hash' => hash('sha256', $gatewayMac.implode(',', $interfaceMacs)),
                'interface_macs' => $interfaceMacs,
                'ap_mac_snapshot' => $classifiedApMacs,
            ],
            'detected_devices' => $detectedDevices,
        ];
    }
}
