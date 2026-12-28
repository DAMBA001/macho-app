<?php

namespace App\Services;

use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\MikrotikPullMonitoringRun;
use App\Models\MikrotikPushSnapshot;
use App\Models\NetworkFaultEvent;
use App\Models\ScanResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class NetworkFaultIntelligenceService
{
    private const REACHABILITY_FAULTS = ['gateway_unreachable', 'pull_monitoring_failed', 'pull_monitoring_skipped'];

    private const SIGHTING_FAULTS = ['missing_interface_group', 'missing_infrastructure_device', 'client_churn'];

    public function __construct(
        private readonly DeviceObservationService $observations
    ) {
    }

    public function analyzeScanResult(ScanResult $scanResult): Collection
    {
        $scanResult->loadMissing(['detectedDevices', 'gatewayHealth', 'mikrotikDevice']);

        $currentMacs = $scanResult->detectedDevices
            ->map(fn ($device) => $this->observations->normalizeMac((string) $device->mac_address))
            ->filter(fn (string $mac) => strlen($mac) === 17)
            ->unique()
            ->values();

        $currentInterfaces = $this->currentInterfacesFromScan($scanResult);

        if ($scanResult->gatewayHealth && in_array($scanResult->gatewayHealth->status, ['offline', 'unreachable'], true)) {
            return collect([
                $this->upsertEvent([
                    'account_id' => $scanResult->account_id,
                    'site_id' => $scanResult->site_id,
                    'mikrotik_device_id' => $scanResult->mikrotik_device_id,
                    'scan_result_id' => $scanResult->id,
                    'source_type' => 'scan_result',
                    'source_id' => $scanResult->id,
                    'severity' => $scanResult->gatewayHealth->status === 'offline' ? 'critical' : 'high',
                    'fault_type' => 'gateway_unreachable',
                    'suspected_scope' => $scanResult->gatewayHealth->status === 'offline' ? 'gateway' : 'uplink',
                    'title' => 'Gateway is not reachable',
                    'summary' => 'The stored gateway health status for this scan is ' . $scanResult->gatewayHealth->status . '. Downstream AP checks should wait until gateway reachability is confirmed.',
                    'recommendation' => 'Check router power, WAN/uplink, reachability, and credentials before checking downstream APs.',
                    'evidence_json' => [
                        'gateway_health_status' => $scanResult->gatewayHealth->status,
                        'scan_result_id' => $scanResult->id,
                    ],
                    'first_detected_at' => $scanResult->finished_at ?? now(),
                    'last_detected_at' => $scanResult->finished_at ?? now(),
                ]),
            ]);
        }

        if ($scanResult->scan_status === 'success') {
            $this->resolveReachabilityEvents(
                $scanResult->account_id,
                $scanResult->site_id,
                $scanResult->mikrotik_device_id,
                $scanResult->finished_at ?? now()
            );
        }

        return $this->analyzeCurrentSightings(
            accountId: $scanResult->account_id,
            siteId: $scanResult->site_id,
            deviceId: $scanResult->mikrotik_device_id,
            currentMacs: $currentMacs,
            currentInterfaces: $currentInterfaces,
            source: [
                'scan_result_id' => $scanResult->id,
                'source_type' => 'scan_result',
                'source_id' => $scanResult->id,
            ],
            detectedAt: $scanResult->finished_at ?? now()
        );
    }

    public function analyzePushSnapshot(MikrotikPushSnapshot $snapshot): Collection
    {
        $snapshot->loadMissing('mikrotikDevice');
        $payload = $snapshot->payload_json ?? [];
        $currentMacs = $this->currentMacsFromPayload($payload);
        $currentInterfaces = $this->currentInterfacesFromPayload($payload);

        $this->resolveReachabilityEvents(
            $snapshot->account_id,
            $snapshot->site_id,
            $snapshot->mikrotik_device_id,
            $snapshot->captured_at ?? $snapshot->received_at ?? now()
        );

        return $this->analyzeCurrentSightings(
            accountId: $snapshot->account_id,
            siteId: $snapshot->site_id,
            deviceId: $snapshot->mikrotik_device_id,
            currentMacs: $currentMacs,
            currentInterfaces: $currentInterfaces,
            source: [
                'mikrotik_push_snapshot_id' => $snapshot->id,
                'source_type' => 'mikrotik_push_snapshot',
                'source_id' => $snapshot->id,
            ],
            detectedAt: $snapshot->captured_at ?? $snapshot->received_at ?? now()
        );
    }

    public function analyzePullMonitoringRun(MikrotikPullMonitoringRun $run): Collection
    {
        $run->loadMissing('scanResult');

        if ($run->scanResult && $run->status === 'succeeded') {
            return $this->analyzeScanResult($run->scanResult);
        }

        if (! in_array($run->status, ['failed', 'skipped'], true)) {
            return collect();
        }

        $scope = Str::contains((string) $run->error_code, ['auth', 'credential', 'permission'])
            ? 'gateway'
            : 'uplink';
        $severity = $run->status === 'failed' ? 'high' : 'low';
        $summary = $this->safeText($run->error_message ?: 'Scheduled pull monitoring could not complete.');

        return collect([
            $this->upsertEvent([
                'account_id' => $run->account_id,
                'site_id' => $run->site_id,
                'mikrotik_device_id' => $run->mikrotik_device_id,
                'scan_result_id' => $run->scan_result_id,
                'mikrotik_pull_monitoring_run_id' => $run->id,
                'source_type' => 'mikrotik_pull_monitoring_run',
                'source_id' => $run->id,
                'severity' => $severity,
                'fault_type' => $run->status === 'failed' ? 'pull_monitoring_failed' : 'pull_monitoring_skipped',
                'suspected_scope' => $scope,
                'title' => $run->status === 'failed' ? 'Scheduled pull could not reach the gateway' : 'Scheduled pull was skipped',
                'summary' => $summary,
                'recommendation' => 'Check router power, WAN/uplink, reachability, and credentials before checking downstream APs.',
                'evidence_json' => [
                    'pull_monitoring_run_id' => $run->id,
                    'status' => $run->status,
                    'error_code' => $run->error_code,
                    'scanner_mode' => $run->scanner_mode,
                ],
                'first_detected_at' => $run->finished_at ?? $run->started_at ?? now(),
                'last_detected_at' => $run->finished_at ?? $run->started_at ?? now(),
            ]),
        ]);
    }

    public function analyzeSite(int $siteId, ?int $deviceId = null): Collection
    {
        $query = ScanResult::query()
            ->where('site_id', $siteId)
            ->where('scan_status', 'success')
            ->latest('finished_at');

        if ($deviceId !== null) {
            $query->where('mikrotik_device_id', $deviceId);
        }

        $scanResult = $query->first();

        if ($scanResult) {
            return $this->analyzeScanResult($scanResult);
        }

        $device = $deviceId !== null
            ? MikrotikDevice::where('site_id', $siteId)->find($deviceId)
            : MikrotikDevice::where('site_id', $siteId)->first();

        if (! $device) {
            return collect();
        }

        return collect([
            $this->upsertEvent([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'source_type' => 'site_observations',
                'source_id' => $device->id,
                'severity' => 'info',
                'fault_type' => 'insufficient_history',
                'suspected_scope' => 'unknown',
                'title' => 'Not enough stored evidence for fault location',
                'summary' => 'No successful stored scan was available for this gateway, so fault location intelligence cannot compare current sightings against history yet.',
                'recommendation' => 'Need more history or another snapshot/scan.',
                'evidence_json' => [
                    'site_id' => $device->site_id,
                    'mikrotik_device_id' => $device->id,
                ],
                'first_detected_at' => now(),
                'last_detected_at' => now(),
            ]),
        ]);
    }

    private function analyzeCurrentSightings(int $accountId, int $siteId, int $deviceId, Collection $currentMacs, Collection $currentInterfaces, array $source, mixed $detectedAt): Collection
    {
        $observations = DeviceObservation::query()
            ->where('account_id', $accountId)
            ->where('site_id', $siteId)
            ->where('mikrotik_device_id', $deviceId)
            ->get();

        if ($observations->isEmpty() || $currentMacs->isEmpty()) {
            return collect([
                $this->upsertEvent(array_merge($source, [
                    'account_id' => $accountId,
                    'site_id' => $siteId,
                    'mikrotik_device_id' => $deviceId,
                    'severity' => 'info',
                    'fault_type' => 'insufficient_history',
                    'suspected_scope' => 'unknown',
                    'title' => 'Not enough stored evidence for fault location',
                    'summary' => 'Fault location intelligence needs historical observations and current sightings before it can compare missing devices safely.',
                    'recommendation' => 'Need more history or another snapshot/scan.',
                    'evidence_json' => [
                        'observation_count' => $observations->count(),
                        'current_sighting_count' => $currentMacs->count(),
                    ],
                    'first_detected_at' => $detectedAt,
                    'last_detected_at' => $detectedAt,
                ])),
            ]);
        }

        $this->resolveSupersededEvents($accountId, $siteId, $deviceId, ['insufficient_history'], collect(), $detectedAt);

        $missing = $observations
            ->filter(fn (DeviceObservation $observation) => ! $currentMacs->contains($this->observations->normalizeMac((string) $observation->mac_address)))
            ->values();

        if ($missing->isEmpty()) {
            $this->resolveSupersededEvents($accountId, $siteId, $deviceId, self::SIGHTING_FAULTS, collect(), $detectedAt);

            return collect();
        }

        $infraMissing = $missing->filter(fn (DeviceObservation $observation) => $this->isInfrastructureSignificant($observation))->values();
        $events = collect();

        $interfaceGroups = $infraMissing
            ->filter(fn (DeviceObservation $observation) => filled($observation->bridge_interface))
            ->groupBy(fn (DeviceObservation $observation) => (string) $observation->bridge_interface);

        foreach ($interfaceGroups as $interface => $group) {
            if ($group->count() < 2) {
                continue;
            }

            $highCount = $group->where('confidence_band', 'High')->count();
            $mediumCount = $group->where('confidence_band', 'Medium')->count();
            $severity = $highCount >= 2 || $group->count() >= 4 ? 'high' : 'medium';

            $events->push($this->upsertEvent(array_merge($source, [
                'account_id' => $accountId,
                'site_id' => $siteId,
                'mikrotik_device_id' => $deviceId,
                'severity' => $severity,
                'fault_type' => 'missing_interface_group',
                'suspected_scope' => 'downstream_chain',
                'suspected_interface' => $interface,
                'title' => 'Several stable devices disappeared behind ' . $interface,
                'summary' => $group->count() . ' infrastructure-significant observations that usually appear on ' . $interface . ' were not present in the latest stored evidence.',
                'recommendation' => 'Check cable/power/AP chain connected to ' . $interface . '.',
                'evidence_json' => $this->missingEvidence($group, [
                    'current_sighting_count' => $currentMacs->count(),
                    'current_interfaces' => $currentInterfaces->values()->all(),
                ]),
                'affected_observation_count' => $group->count(),
                'affected_high_confidence_count' => $highCount,
                'affected_medium_confidence_count' => $mediumCount,
                'first_detected_at' => $detectedAt,
                'last_detected_at' => $detectedAt,
            ])));
        }

        if ($infraMissing->count() === 1 && $events->isEmpty()) {
            $missingDevice = $infraMissing->first();
            $severity = $missingDevice->confidence_band === 'High' && (int) $missingDevice->seen_count > 1 ? 'high' : 'medium';

            $events->push($this->upsertEvent(array_merge($source, [
                'account_id' => $accountId,
                'site_id' => $siteId,
                'mikrotik_device_id' => $deviceId,
                'severity' => $severity,
                'fault_type' => 'missing_infrastructure_device',
                'suspected_scope' => 'ap_or_cpe',
                'suspected_interface' => $missingDevice->bridge_interface,
                'suspected_device_mac' => $this->observations->normalizeMac((string) $missingDevice->mac_address),
                'suspected_device_hostname' => $missingDevice->hostname,
                'title' => 'Stable AP/CPE candidate is missing',
                'summary' => 'A stable infrastructure-significant observation is absent while other devices remain visible.',
                'recommendation' => 'Check this AP/CPE power, cable, and upstream connection.',
                'evidence_json' => $this->missingEvidence(collect([$missingDevice]), [
                    'current_sighting_count' => $currentMacs->count(),
                ]),
                'affected_observation_count' => 1,
                'affected_high_confidence_count' => $missingDevice->confidence_band === 'High' ? 1 : 0,
                'affected_medium_confidence_count' => $missingDevice->confidence_band === 'Medium' ? 1 : 0,
                'first_detected_at' => $detectedAt,
                'last_detected_at' => $detectedAt,
            ])));
        }

        if ($events->isEmpty()) {
            $severity = $missing->whereIn('confidence_band', ['High', 'Medium'])->isNotEmpty() ? 'low' : 'info';

            $events->push($this->upsertEvent(array_merge($source, [
                'account_id' => $accountId,
                'site_id' => $siteId,
                'mikrotik_device_id' => $deviceId,
                'severity' => $severity,
                'fault_type' => 'client_churn',
                'suspected_scope' => 'client_churn',
                'title' => 'Mostly client devices changed since prior evidence',
                'summary' => $missing->count() . ' low-confidence or client-like observations are not present in the latest stored evidence.',
                'recommendation' => 'Likely normal client movement; monitor for repeated pattern.',
                'evidence_json' => $this->missingEvidence($missing, [
                    'current_sighting_count' => $currentMacs->count(),
                ]),
                'affected_observation_count' => $missing->count(),
                'affected_high_confidence_count' => $missing->where('confidence_band', 'High')->count(),
                'affected_medium_confidence_count' => $missing->where('confidence_band', 'Medium')->count(),
                'first_detected_at' => $detectedAt,
                'last_detected_at' => $detectedAt,
            ])));
        }

        $this->resolveSupersededEvents($accountId, $siteId, $deviceId, self::SIGHTING_FAULTS, $events, $detectedAt);

        return $events;
    }

    private function upsertEvent(array $attributes): NetworkFaultEvent
    {
        $detectedAt = $attributes['last_detected_at'] ?? now();
        $key = [
            'account_id' => $attributes['account_id'],
            'site_id' => $attributes['site_id'],
            'mikrotik_device_id' => $attributes['mikrotik_device_id'] ?? null,
            'status' => 'open',
            'fault_type' => $attributes['fault_type'] ?? null,
            'suspected_scope' => $attributes['suspected_scope'] ?? null,
            'suspected_interface' => $attributes['suspected_interface'] ?? null,
            'suspected_device_mac' => $attributes['suspected_device_mac'] ?? null,
        ];

        $event = NetworkFaultEvent::firstOrNew($key);

        if (! $event->exists) {
            $event->first_detected_at = $attributes['first_detected_at'] ?? $detectedAt;
        }

        $event->fill(array_merge($attributes, [
            'status' => 'open',
            'summary' => $this->safeText($attributes['summary'] ?? null),
            'recommendation' => $this->safeText($attributes['recommendation'] ?? null),
            'last_detected_at' => $detectedAt,
            'resolved_at' => null,
        ]));
        $event->save();
        app(FaultAlertService::class)->evaluate($event);

        return $event;
    }

    private function resolveReachabilityEvents(int $accountId, int $siteId, int $deviceId, mixed $detectedAt): void
    {
        $this->resolveSupersededEvents($accountId, $siteId, $deviceId, self::REACHABILITY_FAULTS, collect(), $detectedAt);
    }

    /**
     * Close open events of these types that the latest evidence no longer shows.
     */
    private function resolveSupersededEvents(int $accountId, int $siteId, int $deviceId, array $types, Collection $current, mixed $detectedAt): void
    {
        NetworkFaultEvent::query()
            ->where('account_id', $accountId)
            ->where('site_id', $siteId)
            ->where('mikrotik_device_id', $deviceId)
            ->where('status', 'open')
            ->whereIn('fault_type', $types)
            ->whereNotIn('id', $current->pluck('id')->all())
            ->get()
            ->each(function (NetworkFaultEvent $event) use ($detectedAt): void {
                if ($event->last_detected_at?->gt($detectedAt)) {
                    return;
                }

                $event->update([
                    'status' => 'resolved',
                    'resolved_at' => $detectedAt,
                    'last_detected_at' => $detectedAt,
                ]);
                app(FaultAlertService::class)->evaluate($event->fresh());
            });
    }

    private function isInfrastructureSignificant(DeviceObservation $observation): bool
    {
        $category = (string) $observation->device_category;
        $band = (string) $observation->confidence_band;

        if ($band === 'High' && in_array($category, ['likely_ap', 'possible_ap', 'router', 'gateway'], true)) {
            return true;
        }

        if ($band === 'Medium' && $category === 'possible_ap') {
            return true;
        }

        if ((int) $observation->seen_count > 1 && in_array($category, ['likely_ap', 'possible_ap'], true)) {
            return true;
        }

        $hints = strtolower($observation->hostname . ' ' . $observation->vendor);

        return (int) $observation->seen_count > 1
            && preg_match('/\b(ap|cpe|wifi|router|mikrotik|ubiquiti|tp-link|tplink|tenda|eap)\b/i', $hints) === 1;
    }

    private function missingEvidence(Collection $observations, array $extra = []): array
    {
        return array_merge($extra, [
            'missing_observations' => $observations->map(fn (DeviceObservation $observation) => [
                'mac_address' => $this->observations->normalizeMac((string) $observation->mac_address),
                'hostname' => $observation->hostname,
                'vendor' => $observation->vendor,
                'bridge_interface' => $observation->bridge_interface,
                'device_category' => $observation->device_category,
                'confidence_band' => $observation->confidence_band,
                'confidence_score' => $observation->confidence_score,
                'seen_count' => $observation->seen_count,
                'last_seen_at' => $observation->last_seen_at?->toISOString(),
            ])->values()->all(),
        ]);
    }

    private function currentMacsFromPayload(array $payload): Collection
    {
        return collect(['bridge_hosts', 'arp_entries', 'dhcp_leases'])
            ->flatMap(fn (string $key) => is_array($payload[$key] ?? null) ? $payload[$key] : [])
            ->filter(fn ($record) => is_array($record))
            ->map(fn (array $record) => $this->observations->normalizeMac((string) ($record['mac_address'] ?? '')))
            ->filter(fn (string $mac) => strlen($mac) === 17)
            ->unique()
            ->values();
    }

    private function currentInterfacesFromPayload(array $payload): Collection
    {
        return collect(['bridge_hosts', 'arp_entries'])
            ->flatMap(fn (string $key) => is_array($payload[$key] ?? null) ? $payload[$key] : [])
            ->filter(fn ($record) => is_array($record))
            ->pluck('interface')
            ->filter()
            ->map(fn ($interface) => (string) $interface)
            ->unique()
            ->values();
    }

    private function currentInterfacesFromScan(ScanResult $scanResult): Collection
    {
        return collect($scanResult->raw_summary_json['detected_devices'] ?? [])
            ->filter(fn ($record) => is_array($record))
            ->pluck('bridge_interface')
            ->filter()
            ->map(fn ($interface) => (string) $interface)
            ->unique()
            ->values();
    }

    private function safeText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/(password|token|secret)\s*[=:]\s*\S+/i', '$1=[redacted]', $text) ?? $text;

        return Str::limit($text, 1000, '');
    }
}
