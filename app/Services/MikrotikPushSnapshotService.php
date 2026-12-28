<?php

namespace App\Services;

use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\MikrotikPushSnapshot;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MikrotikPushSnapshotService
{
    public function __construct(
        private readonly DeviceObservationService $observations
    ) {
    }

    public function ingest(MikrotikDevice $device, array $payload, ?string $sourceIp = null): MikrotikPushSnapshot
    {
        if (! app(PlanLimitService::class)->allowsForAccountId((int) $device->account_id, 'continuous_monitoring')) {
            throw new HttpResponseException(response()->json([
                'message' => 'Push monitoring is not included in this account plan.',
            ], 403));
        }

        return DB::transaction(function () use ($device, $payload, $sourceIp) {
            $receivedAt = now();

            $snapshot = MikrotikPushSnapshot::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'payload_json' => $payload,
                'identity' => Arr::get($payload, 'identity'),
                'routeros_version' => Arr::get($payload, 'routeros_version'),
                'model' => Arr::get($payload, 'model'),
                'cpu_load' => $this->nullableInt(Arr::get($payload, 'cpu_load'), 0, 100),
                'free_memory' => $this->nullableInt(Arr::get($payload, 'free_memory'), 0),
                'total_memory' => $this->nullableInt(Arr::get($payload, 'total_memory'), 0),
                'captured_at' => Arr::get($payload, 'captured_at'),
                'source_ip' => $sourceIp,
                'received_at' => $receivedAt,
                'status' => 'received',
            ]);

            $touched = $this->upsertObservations($device, $snapshot, $payload);

            $snapshot->update([
                'status' => 'processed',
                'processed_at' => now(),
                'observations_touched' => $touched->count(),
            ]);

            $device->update([
                'last_push_seen_at' => $receivedAt,
                'last_push_ip' => $sourceIp,
                'router_identity' => Arr::get($payload, 'identity', $device->router_identity),
                'routeros_version' => Arr::get($payload, 'routeros_version', $device->routeros_version),
                'board_name' => Arr::get($payload, 'model', $device->board_name),
                'last_seen_at' => $receivedAt,
                'status' => 'online',
            ]);

            if ($touched->isNotEmpty()) {
                app(AccessPointStatusService::class)->apply(
                    (int) $device->account_id,
                    (int) $device->site_id,
                    (int) $device->id,
                    $touched->pluck('mac_address'),
                    $receivedAt,
                );
            }

            app(NetworkFaultIntelligenceService::class)->analyzePushSnapshot($snapshot);

            return $snapshot->refresh();
        });
    }

    private function upsertObservations(MikrotikDevice $device, MikrotikPushSnapshot $snapshot, array $payload): Collection
    {
        $records = collect();

        foreach ($this->listPayload($payload, 'bridge_hosts') as $bridgeHost) {
            $mac = $this->normalizedMacFrom($bridgeHost);

            if ($mac === null) {
                continue;
            }

            $records[$mac] = array_merge($records[$mac] ?? [], [
                'mac_address' => $mac,
                'source_bridge' => true,
                'bridge_interface' => $bridgeHost['interface'] ?? null,
                'bridge' => $bridgeHost['bridge'] ?? null,
            ]);
        }

        foreach ($this->listPayload($payload, 'arp_entries') as $arpEntry) {
            $mac = $this->normalizedMacFrom($arpEntry);

            if ($mac === null) {
                continue;
            }

            $records[$mac] = array_merge($records[$mac] ?? [], [
                'mac_address' => $mac,
                'source_arp' => true,
                'arp_ip' => $arpEntry['ip_address'] ?? null,
                'arp_interface' => $arpEntry['interface'] ?? null,
            ]);
        }

        foreach ($this->listPayload($payload, 'dhcp_leases') as $lease) {
            $mac = $this->normalizedMacFrom($lease);

            if ($mac === null) {
                continue;
            }

            $records[$mac] = array_merge($records[$mac] ?? [], [
                'mac_address' => $mac,
                'source_dhcp' => true,
                'dhcp_ip' => $lease['ip_address'] ?? null,
                'hostname' => $lease['hostname'] ?? null,
                'dhcp_status' => $lease['status'] ?? null,
                'vendor' => $lease['vendor'] ?? null,
            ]);
        }

        return $records
            ->map(fn (array $record) => $this->upsertObservation($device, $snapshot, $record))
            ->values();
    }

    private function upsertObservation(MikrotikDevice $device, MikrotikPushSnapshot $snapshot, array $record): DeviceObservation
    {
        $score = $this->confidenceScore($record);
        $observedAt = $snapshot->captured_at ?? $snapshot->received_at ?? now();
        $category = $this->deviceCategory($record, $score);

        $observation = DeviceObservation::firstOrNew([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'mac_address' => $record['mac_address'],
        ]);

        if (! $observation->exists) {
            $observation->first_seen_at = $observedAt;
            $observation->seen_count = 0;
        }

        $observation->fill([
            'ip_address' => $record['dhcp_ip'] ?? $record['arp_ip'] ?? null,
            'hostname' => $record['hostname'] ?? null,
            'vendor' => $record['vendor'] ?? null,
            'bridge_interface' => $record['bridge_interface'] ?? $record['arp_interface'] ?? null,
            'device_category' => $category,
            'confidence_score' => $score,
            'confidence_band' => $this->observations->confidenceBand($score),
            'evidence_json' => [
                'source_bridge' => (bool) ($record['source_bridge'] ?? false),
                'source_dhcp' => (bool) ($record['source_dhcp'] ?? false),
                'source_arp' => (bool) ($record['source_arp'] ?? false),
                'bridge' => $record['bridge'] ?? null,
                'bridge_interface' => $record['bridge_interface'] ?? null,
                'arp_interface' => $record['arp_interface'] ?? null,
                'dhcp_status' => $record['dhcp_status'] ?? null,
                'push_snapshot_id' => $snapshot->id,
            ],
            'reasons_json' => [
                'reasons' => $this->reasons($record, $category),
                'warnings' => ['Push snapshot observations are read-only evidence and require field verification.'],
            ],
            'last_seen_at' => $observedAt,
            'missed_count' => 0,
            'source' => 'push_snapshot',
        ]);

        $observation->seen_count = (int) $observation->seen_count + 1;
        $observation->save();

        return $observation;
    }

    private function listPayload(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function normalizedMacFrom(array $record): ?string
    {
        $raw = (string) ($record['mac_address'] ?? '');

        if ($raw === '') {
            return null;
        }

        $normalized = $this->observations->normalizeMac($raw);

        return strlen($normalized) === 17 ? $normalized : null;
    }

    private function confidenceScore(array $record): int
    {
        $hostname = strtolower((string) ($record['hostname'] ?? ''));
        $ip = (string) ($record['dhcp_ip'] ?? $record['arp_ip'] ?? '');

        if (preg_match('/(^|[^a-z0-9])(ap|eap|cpe|wifi|router|ew)[a-z0-9-]*/i', $hostname)) {
            return 65;
        }

        if (($record['source_bridge'] ?? false) && preg_match('/\.(1|254)$/', $ip)) {
            return 55;
        }

        return ($record['source_bridge'] ?? false) ? 35 : 20;
    }

    private function deviceCategory(array $record, int $score): string
    {
        return $score >= 50 ? 'possible_ap' : 'client_unknown';
    }

    private function reasons(array $record, string $category): array
    {
        $reasons = [];

        if ($record['source_bridge'] ?? false) {
            $reasons[] = 'Seen in pushed bridge host evidence.';
        }

        if ($record['source_arp'] ?? false) {
            $reasons[] = 'Matched in pushed ARP evidence.';
        }

        if ($record['source_dhcp'] ?? false) {
            $reasons[] = 'Matched in pushed DHCP lease evidence.';
        }

        if ($category === 'possible_ap') {
            $reasons[] = 'Conservative push snapshot AP candidate; confirm in the field before treating as infrastructure.';
        }

        return $reasons;
    }

    private function nullableInt(mixed $value, int $min, ?int $max = null): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        if ($int === false || $int < $min) {
            return null;
        }

        if ($max !== null && $int > $max) {
            return null;
        }

        return $int;
    }
}
