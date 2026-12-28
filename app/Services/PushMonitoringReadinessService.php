<?php

namespace App\Services;

use App\Models\MikrotikDevice;
use App\Models\NetworkFaultEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;

class PushMonitoringReadinessService
{
    public function __construct(
        private readonly RouterOsPushScriptGenerator $scripts
    ) {
    }

    public function evaluate(MikrotikDevice $device): array
    {
        $endpointUrl = $this->scripts->endpointUrl($device);
        $endpoint = $this->classifyEndpoint($endpointUrl);
        $recentSnapshots = $device->pushSnapshots()
            ->latest('received_at')
            ->limit(5)
            ->get();
        $latestSnapshot = $recentSnapshots->first();
        $snapshotQuality = $this->snapshotQuality($latestSnapshot?->payload_json ?? []);
        $openPushFaults = NetworkFaultEvent::where('mikrotik_device_id', $device->id)
            ->where('source_type', 'mikrotik_push_snapshot')
            ->where('status', 'open')
            ->count();

        $checks = [
            $this->endpointCheck($endpoint),
            $this->httpsCheck($endpoint),
            $this->tokenCheck($device),
            $this->tokenRotationCheck($device),
            $this->lastPushCheck($device),
            $this->snapshotQualityCheck($recentSnapshots->count(), $snapshotQuality),
            $this->schedulerCheck(),
            $this->productionOpsCheck(),
            $this->pushFaultCheck($openPushFaults),
        ];

        $status = $this->overallStatus($checks);

        return [
            'status' => $status,
            'label' => $this->statusLabel($status, $endpoint),
            'endpoint_url' => $endpointUrl,
            'endpoint' => $endpoint,
            'checks' => $checks,
            'recommendations' => $this->recommendations($checks),
            'next_action' => $this->nextAction($checks),
            'recent_snapshot_count' => $recentSnapshots->count(),
            'snapshot_quality' => $snapshotQuality,
            'last_push_seen_at' => $device->last_push_seen_at,
            'last_push_source_ip' => $device->last_push_ip,
            'open_push_fault_count' => $openPushFaults,
        ];
    }

    /** Removes hosting and server-configuration details before customers see them. */
    public function forCustomer(array $readiness): array
    {
        $checks = collect($readiness['checks'])
            ->reject(fn (array $check) => $check['key'] === 'production_ops')
            ->map(function (array $check) {
                if ($check['key'] === 'endpoint_reachability' && $check['status'] !== 'pass') {
                    $check['message'] = 'This endpoint is not reachable from a field MikroTik.';
                    $check['recommendation'] = 'Contact support about the push monitoring endpoint.';
                }

                if ($check['key'] === 'https' && $check['status'] !== 'pass') {
                    $check['message'] = 'This endpoint does not use HTTPS.';
                    $check['recommendation'] = 'Contact support before using push monitoring in the field.';
                }

                return $check;
            })
            ->values()
            ->all();

        return array_merge($readiness, [
            'checks' => $checks,
            'recommendations' => $this->recommendations($checks),
            'next_action' => $this->nextAction($checks),
        ]);
    }

    public function classifyEndpoint(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $reasons = [];

        if ($host === '') {
            $reasons[] = 'Endpoint URL is missing a host.';
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $reasons[] = 'Endpoint points to localhost.';
        }

        if (str_ends_with($host, '.test') || str_ends_with($host, '.local') || str_ends_with($host, '.lan')) {
            $reasons[] = 'Endpoint uses a local-only hostname.';
        }

        if ($this->isPrivateIpv4($host)) {
            $reasons[] = 'Endpoint uses a private LAN IP address.';
        }

        return [
            'url' => $url,
            'scheme' => $scheme,
            'host' => $host,
            'is_https' => $scheme === 'https',
            'is_http' => $scheme === 'http',
            'is_local_or_private' => $reasons !== [],
            'reasons' => $reasons,
        ];
    }

    private function endpointCheck(array $endpoint): array
    {
        if ($endpoint['is_local_or_private']) {
            return $this->check(
                'endpoint_reachability',
                'fail',
                'Not ready for field MikroTik',
                implode(' ', $endpoint['reasons']) . ' A field MikroTik cannot reach a laptop-only or private APP_URL.',
                'Deploy MACHO APP to a public domain and set APP_URL to that HTTPS URL before going to site.'
            );
        }

        return $this->check(
            'endpoint_reachability',
            'pass',
            'Endpoint appears field reachable',
            'Endpoint host is not localhost, a private IP, or a local-only development hostname.',
            null
        );
    }

    private function httpsCheck(array $endpoint): array
    {
        if ($endpoint['is_https']) {
            return $this->check('https', 'pass', 'HTTPS endpoint', 'Endpoint uses HTTPS.', null);
        }

        return $this->check(
            'https',
            'warn',
            'HTTPS recommended',
            'Endpoint is not HTTPS. HTTP can work in local testing, but field deployment should use HTTPS.',
            'Use a public HTTPS URL before trusting field push monitoring.'
        );
    }

    private function tokenCheck(MikrotikDevice $device): array
    {
        if (! $device->push_enabled) {
            return $this->check(
                'push_token',
                'fail',
                'Push monitoring disabled',
                'This gateway will reject push snapshots until push monitoring is enabled.',
                'Enable push monitoring and copy the one-time token.'
            );
        }

        if ($device->push_token_hash === null) {
            return $this->check(
                'push_token',
                'fail',
                'Push token missing',
                'Push monitoring is enabled but no token hash is stored.',
                'Rotate the push token and copy the new one-time token.'
            );
        }

        return $this->check('push_token', 'pass', 'Push token enabled', 'Push monitoring is enabled and a token hash exists.', null);
    }

    private function tokenRotationCheck(MikrotikDevice $device): array
    {
        if ($device->push_token_last_rotated_at === null) {
            return $this->check(
                'token_rotation',
                'warn',
                'Token rotation unknown',
                'No token rotation timestamp is available.',
                'Rotate the token before real field deployment.'
            );
        }

        if ($device->push_token_last_rotated_at->lt(now()->subDays(30))) {
            return $this->check(
                'token_rotation',
                'warn',
                'Token is older than 30 days',
                'The token was last rotated ' . $device->push_token_last_rotated_at->diffForHumans() . '.',
                'Rotate the token before the field pilot if there is any exposure risk.'
            );
        }

        return $this->check('token_rotation', 'pass', 'Token recently rotated', 'Token rotation timestamp is recent enough for a pilot.', null);
    }

    private function lastPushCheck(MikrotikDevice $device): array
    {
        if ($device->last_push_seen_at === null) {
            return $this->check(
                'last_push',
                'warn',
                'No push seen yet',
                'MACHO APP has not received a push snapshot from this gateway.',
                'Run the basic heartbeat script once manually and confirm a snapshot appears.'
            );
        }

        $ageStatus = $device->last_push_seen_at->gte(now()->subMinutes(30)) ? 'pass' : 'warn';

        return $this->check(
            'last_push',
            $ageStatus,
            $ageStatus === 'pass' ? 'Recent push seen' : 'Push seen, but not recently',
            'Last push: ' . $this->dateText($device->last_push_seen_at) . '. Source IP: ' . ($device->last_push_ip ?: 'Unknown') . '.',
            $ageStatus === 'pass' ? null : 'Run the heartbeat script again before field deployment.'
        );
    }

    private function snapshotQualityCheck(int $recentCount, array $quality): array
    {
        if ($recentCount === 0) {
            return $this->check(
                'snapshot_quality',
                'warn',
                'No recent snapshots',
                'No push snapshots are stored yet for this gateway.',
                'Start with the basic heartbeat script and verify the first snapshot.'
            );
        }

        if ($quality['mode'] === 'full') {
            return $this->check(
                'snapshot_quality',
                'pass',
                'Full snapshot evidence seen',
                'Recent payload includes bridge, ARP, or DHCP arrays with rows.',
                null
            );
        }

        return $this->check(
            'snapshot_quality',
            'warn',
            'Heartbeat-only snapshots',
            'Recent payloads are acceptable for phase 1 reachability, but they do not yet include rich topology evidence.',
            'After heartbeat is stable, manually review and test the RouterOS v7 full snapshot script on one gateway.'
        );
    }

    private function schedulerCheck(): array
    {
        return $this->check(
            'manual_scheduler',
            'pass',
            'Scheduler is manual',
            'UI presents an optional scheduler example and 5 to 15 minute interval guidance; MACHO APP does not install it.',
            null
        );
    }

    private function productionOpsCheck(): array
    {
        return $this->check(
            'production_ops',
            'pass',
            'Production checklist shown',
            'Push ingestion itself is HTTP/API based. If you also rely on scheduled jobs, alerts, or queues, configure Laravel scheduler/queue workers on the host.',
            null
        );
    }

    private function pushFaultCheck(int $openPushFaults): array
    {
        if ($openPushFaults > 0) {
            return $this->check(
                'open_push_faults',
                'warn',
                'Open push-related fault intelligence',
                $openPushFaults . ' open fault event(s) are tied to pushed snapshot evidence.',
                'Review the Fault alerts / fault intelligence sections before calling the pilot healthy.'
            );
        }

        return $this->check('open_push_faults', 'pass', 'No open push snapshot faults', 'No open push-sourced fault events were found.', null);
    }

    private function snapshotQuality(array $payload): array
    {
        $counts = [
            'interfaces' => count($this->rows($payload, 'interfaces')),
            'bridge_hosts' => count($this->rows($payload, 'bridge_hosts')),
            'arp_entries' => count($this->rows($payload, 'arp_entries')),
            'dhcp_leases' => count($this->rows($payload, 'dhcp_leases')),
        ];

        $richCount = $counts['bridge_hosts'] + $counts['arp_entries'] + $counts['dhcp_leases'];

        return [
            'mode' => $richCount > 0 ? 'full' : 'heartbeat',
            'counts' => $counts,
        ];
    }

    private function rows(array $payload, string $key): array
    {
        return array_values(array_filter(Arr::get($payload, $key, []), 'is_array'));
    }

    private function overallStatus(array $checks): string
    {
        if (collect($checks)->contains(fn (array $check) => $check['status'] === 'fail')) {
            return 'not_ready';
        }

        if (collect($checks)->contains(fn (array $check) => $check['status'] === 'warn')) {
            return 'warning';
        }

        return 'ready';
    }

    private function statusLabel(string $status, array $endpoint): string
    {
        return match ($status) {
            'ready' => 'Ready for field pilot',
            'warning' => $endpoint['is_local_or_private'] ? 'Ready for local testing' : 'Needs review before field pilot',
            default => 'Not ready for field MikroTik',
        };
    }

    private function recommendations(array $checks): array
    {
        return collect($checks)
            ->pluck('recommendation')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function nextAction(array $checks): string
    {
        $next = collect($checks)
            ->first(fn (array $check) => in_array($check['status'], ['fail', 'warn'], true) && $check['recommendation']);

        return $next['recommendation'] ?? 'Run the heartbeat script manually, confirm the snapshot, then add the scheduler only if stable.';
    }

    private function check(string $key, string $status, string $title, string $message, ?string $recommendation): array
    {
        return compact('key', 'status', 'title', 'message', 'recommendation');
    }

    private function isPrivateIpv4(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        $long = ip2long($host);

        return $this->ipv4InRange($long, '10.0.0.0', 8)
            || $this->ipv4InRange($long, '172.16.0.0', 12)
            || $this->ipv4InRange($long, '192.168.0.0', 16)
            || $this->ipv4InRange($long, '169.254.0.0', 16);
    }

    private function ipv4InRange(int $ip, string $network, int $bits): bool
    {
        $mask = -1 << (32 - $bits);

        return ($ip & $mask) === (ip2long($network) & $mask);
    }

    private function dateText(?CarbonInterface $date): string
    {
        return $date ? $date->diffForHumans() : 'Never';
    }
}
