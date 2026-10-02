<?php

namespace App\Services;

class MikrotikScanParserService
{
    public function __construct(private ?MacManufacturerRegistryService $manufacturerRegistry = null)
    {
        $this->manufacturerRegistry ??= new MacManufacturerRegistryService();
    }

    private const SOURCE_STATUSES = [
        'collected',
        'empty',
        'unsupported',
        'denied',
        'timed_out',
        'error',
        'not_collected',
    ];

    private const SAFE_EVIDENCE_FIELDS = [
        'hotspot_active' => ['mac_address', 'address', 'server', 'login_by'],
        'hotspot_hosts' => ['mac_address', 'address', 'to_address', 'server', 'bridge_port'],
        'hotspot_ip_bindings' => ['mac_address', 'address', 'to_address', 'server', 'type', 'disabled'],
        'ppp_active' => ['caller_id', 'address', 'service'],
        'ip_neighbors' => ['mac_address', 'address', 'identity', 'interface', 'interface_name', 'platform', 'board', 'version', 'discovered_by', 'system_caps', 'system_caps_enabled', 'running'],
    ];

    public function parse(array $scannerResult): array
    {
        if (! ($scannerResult['success'] ?? false)) {
            $message = $scannerResult['safe_message']
                ?? $scannerResult['error']
                ?? 'Real MikroTik scanner failed.';

            return [
                'success' => false,
                'message' => $message,
                'safe_message' => $message,
                'error_code' => $scannerResult['error_code'] ?? 'scanner_failed',
                'technical_hint' => $scannerResult['technical_hint'] ?? null,
                'stage' => $scannerResult['stage'] ?? 'scanner',
            ];
        }

        $raw = $scannerResult['raw'] ?? [];
        $identity = $this->parseIdentity($raw['identity']['output'] ?? '');
        $resource = $this->parseResource($raw['resource']['output'] ?? '');
        $interfaces = $this->parseTerseRows($raw['interfaces']['output'] ?? '');
        $bridgeHosts = $this->parseTerseRows($raw['bridge_hosts']['output'] ?? '');
        $dhcpLeases = $this->parseTerseRows($raw['dhcp_leases']['output'] ?? '');
        $arpEntries = $this->parseTerseRows($raw['arp']['output'] ?? '');

        $interfaceMacs = $this->interfaceMacs($interfaces);
        $gatewayMac = $interfaceMacs[0] ?? '00:00:00:00:00:00';
        $detectedDevices = $this->detectedDevices($bridgeHosts, $dhcpLeases, $arpEntries, $interfaceMacs);
        $apMacSnapshot = collect($detectedDevices)
            ->where('device_category', 'likely_ap')
            ->pluck('mac_address')
            ->values()
            ->all();

        if ($bridgeHosts === []) {
            return [
                'success' => false,
                'message' => 'MikroTik returned no bridge hosts.',
                'safe_message' => 'MikroTik returned no bridge hosts.',
                'error_code' => 'no_bridge_hosts',
                'technical_hint' => 'The read-only scanner reached the router, but /interface bridge host print terse returned no rows.',
                'stage' => 'parse_bridge_hosts',
            ];
        }

        $apLikeCount = collect($detectedDevices)
            ->whereIn('device_category', ['likely_ap', 'possible_ap'])
            ->count();
        $evidence = $this->sanitizeEvidence($scannerResult['evidence'] ?? []);
        $macEvidence = $this->buildMacEvidence($evidence);
        $neighborEvidence = $this->buildNeighborEvidence($evidence['ip_neighbors'] ?? []);
        $observedMacs = collect($detectedDevices)
            ->pluck('mac_address')
            ->merge(array_keys($macEvidence))
            ->merge(array_keys($neighborEvidence))
            ->filter(fn ($mac) => is_string($mac))
            ->unique()
            ->values()
            ->all();

        return [
            'success' => true,
            'mode' => 'real',
            'duration_ms' => $scannerResult['duration_ms'] ?? 0,
            'evidence_schema_version' => isset($scannerResult['evidence_schema_version'])
                ? max(1, (int) $scannerResult['evidence_schema_version'])
                : null,
            'source_status' => $this->sanitizeSourceStatus($scannerResult['source_status'] ?? []),
            'evidence' => $evidence,
            'mac_evidence' => $macEvidence,
            'neighbor_evidence' => $neighborEvidence,
            'manufacturer_evidence' => $this->manufacturerRegistry->resolveMany($observedMacs),
            'gateway' => [
                'router_identity' => $identity ?: 'Unknown MikroTik',
                'board_name' => $resource['board_name'] ?? null,
                'routeros_version' => $resource['routeros_version'] ?? null,
                'gateway_mac' => $gatewayMac,
                'interface_macs' => $interfaceMacs,
                'uptime' => $resource['uptime'] ?? null,
                'cpu_usage_percent' => $resource['cpu_usage_percent'] ?? null,
                'memory_total' => $resource['memory_total'] ?? null,
                'memory_free' => $resource['memory_free'] ?? null,
                'memory_used_percent' => $resource['memory_used_percent'] ?? null,
            ],
            'counts' => [
                'bridge_hosts' => count($bridgeHosts),
                'dhcp_leases' => count($dhcpLeases),
                'arp_entries' => count($arpEntries),
            ],
            'fingerprint' => [
                'gateway_mac' => $gatewayMac,
                'fingerprint_hash' => hash('sha256', $gatewayMac . implode(',', $interfaceMacs)),
                'interface_macs' => $interfaceMacs,
                'ap_mac_snapshot' => $apMacSnapshot,
            ],
            'detected_devices' => $detectedDevices,
        ];
    }

    public function parseIdentity(string $output): ?string
    {
        $fields = $this->parseColonFields($output);

        if (! empty($fields['name'])) {
            return $fields['name'];
        }

        $rows = $this->parseTerseRows($output);

        if (! empty($rows[0]['name'])) {
            return $rows[0]['name'];
        }

        $line = trim(preg_replace('/\s+/', ' ', $output));

        return $line !== '' ? $line : null;
    }

    public function parseResource(string $output): array
    {
        $fields = $this->parseColonFields($output);

        if ($fields === []) {
            $fields = $this->parseTerseRows($output)[0] ?? [];
        }

        $memoryTotal = $this->parseBytes($fields['total-memory'] ?? $fields['total_memory'] ?? null);
        $memoryFree = $this->parseBytes($fields['free-memory'] ?? $fields['free_memory'] ?? null);

        return [
            'uptime' => $fields['uptime'] ?? null,
            'routeros_version' => $fields['version'] ?? null,
            'board_name' => $fields['board-name'] ?? $fields['board_name'] ?? null,
            'cpu_usage_percent' => $this->parsePercent($fields['cpu-load'] ?? $fields['cpu_load'] ?? null),
            'memory_total' => $memoryTotal,
            'memory_free' => $memoryFree,
            'memory_used_percent' => $this->memoryUsedPercent($memoryTotal, $memoryFree),
        ];
    }

    public function parseTerseRows(string $output): array
    {
        $rows = [];

        foreach (preg_split('/\r\n|\r|\n/', trim($output)) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $row = [];

            foreach (str_getcsv($line, ' ', '"', '\\') as $token) {
                $token = trim($token);

                if ($token === '' || ! str_contains($token, '=')) {
                    continue;
                }

                [$key, $value] = explode('=', $token, 2);
                $row[$key] = trim($value, '"');
            }

            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function detectedDevices(array $bridgeHosts, array $dhcpLeases, array $arpEntries, array $interfaceMacs): array
    {
        $devices = [];
        $gatewayMacs = array_flip($interfaceMacs);

        foreach ($bridgeHosts as $row) {
            $mac = $this->normalizeMac($row['mac-address'] ?? null);

            if (! $mac) {
                continue;
            }

            $devices[$mac] = $devices[$mac] ?? $this->baseDevice($mac, isset($gatewayMacs[$mac]));
            $devices[$mac]['source_bridge'] = true;
            $devices[$mac]['bridge_interface'] = $row['interface'] ?? null;
        }

        foreach ($dhcpLeases as $row) {
            $mac = $this->normalizeMac($row['mac-address'] ?? null);

            if (! $mac) {
                continue;
            }

            $devices[$mac] = $devices[$mac] ?? $this->baseDevice($mac, isset($gatewayMacs[$mac]));
            $devices[$mac]['source_dhcp'] = true;
            $devices[$mac]['dhcp_ip'] = $row['address'] ?? null;
            $devices[$mac]['dhcp_hostname'] = $row['host-name'] ?? $row['client-id'] ?? null;
        }

        foreach ($arpEntries as $row) {
            $mac = $this->normalizeMac($row['mac-address'] ?? null);

            if (! $mac) {
                continue;
            }

            $devices[$mac] = $devices[$mac] ?? $this->baseDevice($mac, isset($gatewayMacs[$mac]));
            $devices[$mac]['source_arp'] = true;
            $devices[$mac]['arp_ip'] = $row['address'] ?? null;
        }

        return collect($devices)
            ->map(fn (array $device) => $this->classifyDevice($device))
            ->sortByDesc('confidence_score')
            ->values()
            ->all();
    }

    public function classifyDetectedDevice(array $device): array
    {
        $base = $this->baseDevice($this->normalizeMac($device['mac_address'] ?? '') ?: '00:00:00:00:00:00', (bool) ($device['is_gateway'] ?? false));

        return $this->classifyDevice(array_merge($base, [
            'vendor' => $device['vendor'] ?? 'Unknown',
            'source_bridge' => (bool) ($device['source_bridge'] ?? false),
            'source_dhcp' => (bool) ($device['source_dhcp'] ?? false),
            'source_arp' => (bool) ($device['source_arp'] ?? false),
            'bridge_interface' => $device['bridge_interface'] ?? null,
            'dhcp_ip' => $device['dhcp_ip'] ?? null,
            'dhcp_hostname' => $device['dhcp_hostname'] ?? null,
            'arp_ip' => $device['arp_ip'] ?? null,
        ]));
    }

    private function classifyDevice(array $device): array
    {
        $vendor = $this->vendorForMac($device['mac_address']);
        $hostName = strtolower((string) $device['dhcp_hostname']);
        $ip = $device['dhcp_ip'] ?: $device['arp_ip'];
        $device['vendor'] = $vendor;
        $device['detection_reasons'] = [];
        $device['detection_warnings'] = [];

        if ($device['is_gateway']) {
            $device['confidence_score'] = 0;
            $device['device_category'] = 'router';
            $device['detection_reasons'][] = 'Gateway interface MAC; not an AP candidate';

            return $device;
        }

        $apHostname = preg_match('/(^|[-_.])(ap|cpe|ubnt|radio|tower|ew\d+|eap|wap|omada)([-_.]|$)|nanostation|litebeam|powerbeam|airgrid|airmax|rocket|sector/i', $hostName) === 1;
        $routerHostname = preg_match('/router|gateway|mikrotik|rb\d|gw[-_.]/i', $hostName) === 1;
        $clientHostname = preg_match('/phone|iphone|android|laptop|notebook|tablet|printer|samsung|macbook|galaxy|infinix|tecno|itel|spark|redmi|huawei|oppo|vivo|xiaomi|hot[-_. ]?\d/i', $hostName) === 1;
        $macLikeHostname = preg_match('/^(1:)?[0-9a-f]{2}(:[0-9a-f]{2}){5}$/i', $hostName) === 1;
        $networkVendor = in_array($vendor, ['TP-Link', 'Tenda', 'Ubiquiti', 'MikroTik'], true);
        $arpOnlyIp = $device['source_arp'] && ! $device['source_dhcp'] && filled($device['arp_ip']);
        $noDhcpHostname = ! filled($device['dhcp_hostname']);
        $lanBridgePort = $device['source_bridge']
            && filled($device['bridge_interface'])
            && ! str_starts_with(strtolower((string) $device['bridge_interface']), 'wlan');
        $staticLikeIp = $this->staticLikeIp($ip);

        if ($routerHostname) {
            $device['confidence_score'] = 5;
            $device['device_category'] = 'router';
            $device['detection_reasons'][] = 'Hostname resembles router or gateway';
            $device['detection_warnings'][] = 'Router-mode or NAT devices can hide downstream APs.';

            return $device;
        }

        if ($clientHostname || in_array($vendor, ['Apple', 'Samsung'], true)) {
            $device['confidence_score'] = $device['source_bridge'] ? 20 : 10;
            $device['device_category'] = 'client';
            $device['detection_reasons'][] = $clientHostname ? 'Hostname resembles a phone, laptop, or client' : 'Vendor resembles a client device';
            if ($device['source_dhcp']) {
                $device['detection_reasons'][] = 'Appears as a DHCP client';
            }

            return $device;
        }

        $score = 0;
        if ($device['source_bridge']) {
            $score += 35;
            $device['detection_reasons'][] = 'Seen in bridge host table';
        }
        if ($lanBridgePort) {
            $score += 10;
            $device['detection_reasons'][] = 'Connected through LAN-facing bridge port ' . $device['bridge_interface'];
        }
        if ($apHostname) {
            $score += 35;
            $device['detection_reasons'][] = 'Hostname resembles AP, CPE, radio, or infrastructure equipment';
        }
        if ($networkVendor) {
            $score += 20;
            $device['detection_reasons'][] = 'Vendor resembles network equipment';
        }
        if ($arpOnlyIp) {
            $score += 20;
            $device['detection_reasons'][] = 'ARP-visible management-looking IP without DHCP lease';
            $device['detection_warnings'][] = 'This may be a static management IP; verify it in the field.';
        }
        if ($device['source_bridge'] && $device['source_arp'] && $noDhcpHostname) {
            $score += 8;
            $device['detection_reasons'][] = 'No DHCP hostname; behaves like stable infrastructure';
        }
        if ($staticLikeIp) {
            $score += 15;
            $device['detection_reasons'][] = 'Static-IP-like management address';
            $device['detection_warnings'][] = 'Static-looking IPs still need field verification.';
        }
        if ($device['source_dhcp'] && ! $apHostname) {
            $score -= $networkVendor ? 5 : 15;
            $device['detection_reasons'][] = 'Appears as a DHCP client';
        }
        if ($macLikeHostname) {
            $score -= 10;
            $device['detection_reasons'][] = 'DHCP hostname is only a MAC/client-id, not infrastructure evidence';
        }

        if ($score >= 70) {
            $device['confidence_score'] = min($score, 95);
            $device['device_category'] = 'likely_ap';
            $device['detection_warnings'][] = 'Needs field verification before confirming as an AP.';
            return $device;
        }

        if ($score >= 50) {
            $device['confidence_score'] = $score;
            $device['device_category'] = 'possible_ap';
            $device['detection_warnings'][] = 'Needs field verification before confirming as an AP.';
            return $device;
        }

        $device['confidence_score'] = max($score, 0);
        $device['device_category'] = 'unknown';
        if ($device['detection_reasons'] === []) {
            $device['detection_reasons'][] = 'Seen only in limited read-only scan data';
        }

        return $device;
    }

    private function baseDevice(string $mac, bool $isGateway = false): array
    {
        return [
            'mac_address' => $mac,
            'vendor' => 'Unknown',
            'source_bridge' => false,
            'source_dhcp' => false,
            'source_arp' => false,
            'bridge_interface' => null,
            'is_gateway' => $isGateway,
            'dhcp_ip' => null,
            'dhcp_hostname' => null,
            'arp_ip' => null,
            'confidence_score' => 0,
            'device_category' => 'unknown',
            'detection_reasons' => [],
            'detection_warnings' => [],
        ];
    }

    private function interfaceMacs(array $interfaces): array
    {
        return collect($interfaces)
            ->pluck('mac-address')
            ->map(fn ($mac) => $this->normalizeMac($mac))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function parseColonFields(string $output): array
    {
        $fields = [];

        foreach (preg_split('/\r\n|\r|\n/', trim($output)) as $line) {
            if (preg_match('/^\s*([^:]+):\s*(.*?)\s*$/', $line, $matches)) {
                $fields[trim($matches[1])] = trim($matches[2]);
            }
        }

        return $fields;
    }

    private function parsePercent(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) str_replace('%', '', $value);
    }

    private function parseBytes(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! preg_match('/^([\d.]+)\s*([KMGT]?i?B?)?$/i', trim($value), $matches)) {
            return is_numeric($value) ? (int) $value : null;
        }

        $number = (float) $matches[1];
        $unit = strtolower($matches[2] ?? '');
        $multipliers = [
            'kib' => 1024,
            'kb' => 1024,
            'mib' => 1024 ** 2,
            'mb' => 1024 ** 2,
            'gib' => 1024 ** 3,
            'gb' => 1024 ** 3,
        ];

        return (int) round($number * ($multipliers[$unit] ?? 1));
    }

    private function memoryUsedPercent(?int $total, ?int $free): ?int
    {
        if (! $total || $free === null) {
            return null;
        }

        return (int) round((($total - $free) / $total) * 100);
    }

    private function normalizeMac(?string $mac): ?string
    {
        if (! $mac) {
            return null;
        }

        $hex = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', $mac));

        if (strlen($hex) !== 12) {
            return null;
        }

        return implode(':', str_split($hex, 2));
    }

    private function vendorForMac(string $mac): string
    {
        $prefix = substr($mac, 0, 8);

        return match ($prefix) {
            'C0:25:E9', 'F4:F2:6D', '50:C7:BF' => 'TP-Link',
            '58:D9:D5', 'C8:3A:35', '58:B4:BB' => 'Tenda',
            '24:A4:3C', '78:8A:20' => 'Ubiquiti',
            'A4:C3:F0', 'F0:18:98' => 'Apple',
            '3C:2E:FF', 'E8:50:8B' => 'Samsung',
            default => 'Unknown',
        };
    }

    private function staticLikeIp(?string $ip): bool
    {
        if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        $parts = array_map('intval', explode('.', $ip));
        $last = $parts[3] ?? null;

        return in_array($last, [1, 2, 253, 254], true);
    }

    private function sanitizeSourceStatus(mixed $sourceStatus): array
    {
        if (! is_array($sourceStatus)) {
            return [];
        }

        $sanitized = [];

        foreach ($sourceStatus as $source => $metadata) {
            if (! is_string($source) || ! is_array($metadata)) {
                continue;
            }

            $status = $metadata['status'] ?? null;
            if (! is_string($status) || ! in_array($status, self::SOURCE_STATUSES, true)) {
                continue;
            }

            $entry = ['status' => $status];

            foreach (['row_count', 'duration_ms'] as $numericField) {
                if (isset($metadata[$numericField]) && is_numeric($metadata[$numericField])) {
                    $entry[$numericField] = max(0, (int) $metadata[$numericField]);
                }
            }

            if (isset($metadata['error_category']) && is_string($metadata['error_category'])) {
                $entry['error_category'] = substr(preg_replace('/[^a-z0-9_-]/i', '', $metadata['error_category']) ?? '', 0, 64);
            }

            $sanitized[$source] = $entry;
        }

        return $sanitized;
    }

    private function sanitizeEvidence(mixed $evidence): array
    {
        if (! is_array($evidence)) {
            return [];
        }

        $sanitized = [];

        foreach (self::SAFE_EVIDENCE_FIELDS as $source => $safeFields) {
            $rows = $evidence[$source] ?? null;
            if (! is_array($rows)) {
                continue;
            }

            $sanitized[$source] = collect($rows)
                ->filter(fn ($row) => is_array($row))
                ->take(2000)
                ->map(function (array $row) use ($safeFields): array {
                    $safeRow = collect($row)
                        ->only($safeFields)
                        ->map(fn ($value) => is_scalar($value) || $value === null
                            ? substr((string) $value, 0, 512)
                            : null)
                        ->filter(fn ($value) => $value !== null)
                        ->all();

                    if (array_key_exists('mac_address', $safeRow)) {
                        $mac = $this->normalizeEvidenceMac($safeRow['mac_address']);

                        if ($mac === null) {
                            unset($safeRow['mac_address']);
                        } else {
                            $safeRow['mac_address'] = $mac;
                        }
                    }

                    return $safeRow;
                })
                ->filter()
                ->unique(fn (array $row) => json_encode($row))
                ->values()
                ->all();
        }

        return $sanitized;
    }

    private function buildMacEvidence(array $evidence): array
    {
        $index = [];
        $entry = function (string $mac) use (&$index): array {
            return $index[$mac] ?? [
                'hotspot_active' => false,
                'hotspot_host' => false,
                'hotspot_ip_binding_types' => [],
                'pppoe_active' => false,
            ];
        };

        foreach ($evidence['hotspot_active'] ?? [] as $row) {
            $mac = $this->normalizeEvidenceMac($row['mac_address'] ?? null);
            if ($mac !== null) {
                $item = $entry($mac);
                $item['hotspot_active'] = true;
                $index[$mac] = $item;
            }
        }

        foreach ($evidence['hotspot_hosts'] ?? [] as $row) {
            $mac = $this->normalizeEvidenceMac($row['mac_address'] ?? null);
            if ($mac !== null) {
                $item = $entry($mac);
                $item['hotspot_host'] = true;
                $index[$mac] = $item;
            }
        }

        foreach ($evidence['hotspot_ip_bindings'] ?? [] as $row) {
            $mac = $this->normalizeEvidenceMac($row['mac_address'] ?? null);
            if ($mac === null) {
                continue;
            }

            $item = $entry($mac);
            $type = trim((string) ($row['type'] ?? ''));
            if ($type !== '' && ! in_array($type, $item['hotspot_ip_binding_types'], true)) {
                $item['hotspot_ip_binding_types'][] = $type;
                sort($item['hotspot_ip_binding_types']);
            }
            $index[$mac] = $item;
        }

        foreach ($evidence['ppp_active'] ?? [] as $row) {
            if (strtolower(trim((string) ($row['service'] ?? ''))) !== 'pppoe') {
                continue;
            }

            $mac = $this->normalizeEvidenceMac($row['caller_id'] ?? null);
            if ($mac !== null) {
                $item = $entry($mac);
                $item['pppoe_active'] = true;
                $index[$mac] = $item;
            }
        }

        ksort($index);

        return $index;
    }

    private function buildNeighborEvidence(array $rows): array
    {
        $index = [];
        $scalarFields = [
            'address' => 'addresses',
            'identity' => 'identities',
            'interface' => 'interfaces',
            'interface_name' => 'interface_names',
            'platform' => 'platforms',
            'board' => 'boards',
            'version' => 'versions',
        ];
        $listFields = ['discovered_by', 'system_caps', 'system_caps_enabled', 'running'];

        foreach ($rows as $row) {
            $mac = $this->normalizeEvidenceMac($row['mac_address'] ?? null);
            if ($mac === null) {
                continue;
            }

            $item = $index[$mac] ?? [];

            foreach ($scalarFields as $field => $outputField) {
                $value = trim((string) ($row[$field] ?? ''));
                if ($value !== '' && ! in_array($value, $item[$outputField] ?? [], true)) {
                    $item[$outputField][] = $value;
                }
            }

            foreach ($listFields as $field) {
                foreach (explode(',', (string) ($row[$field] ?? '')) as $value) {
                    $value = trim($value);
                    if ($value !== '' && ! in_array($value, $item[$field] ?? [], true)) {
                        $item[$field][] = $value;
                    }
                }
            }

            foreach ($item as &$values) {
                sort($values);
            }
            unset($values);
            $index[$mac] = $item;
        }

        ksort($index);

        return $index;
    }

    private function normalizeEvidenceMac(mixed $mac): ?string
    {
        if (! is_string($mac)) {
            return null;
        }

        $candidate = trim($mac);

        if (preg_match('/^[A-Fa-f0-9]{12}$/', $candidate)) {
            $hex = $candidate;
        } elseif (preg_match('/^[A-Fa-f0-9]{2}([:-])(?:[A-Fa-f0-9]{2}\1){4}[A-Fa-f0-9]{2}$/', $candidate)) {
            $hex = preg_replace('/[:-]/', '', $candidate);
        } elseif (preg_match('/^[A-Fa-f0-9]{4}(?:\.[A-Fa-f0-9]{4}){2}$/', $candidate)) {
            $hex = str_replace('.', '', $candidate);
        } else {
            return null;
        }

        return implode(':', str_split(strtoupper((string) $hex), 2));
    }
}
