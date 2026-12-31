<?php

namespace App\Services;

use App\Models\MikrotikDevice;
use App\Models\MikrotikPushSnapshot;
use App\Models\PushMonitoringFieldTrial;

class PushMonitoringFieldTrialService
{
    public const DEFAULT_INTERVAL_MINUTES = 10;

    public function __construct(
        private readonly PushMonitoringReadinessService $readiness
    ) {
    }

    public function latestFor(MikrotikDevice $device): ?PushMonitoringFieldTrial
    {
        return PushMonitoringFieldTrial::where('mikrotik_device_id', $device->id)
            ->latest()
            ->first();
    }

    public function latestOrCreate(MikrotikDevice $device): PushMonitoringFieldTrial
    {
        return $this->latestFor($device) ?? $this->create($device);
    }

    public function create(MikrotikDevice $device, array $attributes = []): PushMonitoringFieldTrial
    {
        $readiness = $this->readiness->evaluate($device);
        $trial = PushMonitoringFieldTrial::create([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'status' => 'planned',
            'public_app_url' => config('app.url'),
            'endpoint_url' => $readiness['endpoint_url'],
            'planned_interval_minutes' => self::DEFAULT_INTERVAL_MINUTES,
            'script_mode' => 'heartbeat',
            'checklist_json' => [],
            ...$attributes,
        ]);

        $trial->checklist_json = $this->checklist($device, $trial, $readiness);
        $trial->save();

        return $trial->refresh();
    }

    public function reset(MikrotikDevice $device): PushMonitoringFieldTrial
    {
        return $this->create($device, [
            'status' => 'planned',
            'last_error' => null,
            'notes' => null,
        ]);
    }

    public function summary(MikrotikDevice $device): array
    {
        $trial = $this->latestFor($device);
        $readiness = $this->readiness->evaluate($device);
        $checklist = $this->checklist(
            $device,
            $trial ?? new PushMonitoringFieldTrial([
                'status' => 'not_started',
                'planned_interval_minutes' => self::DEFAULT_INTERVAL_MINUTES,
                'script_mode' => 'heartbeat',
                'checklist_json' => [],
            ]),
            $readiness
        );

        if ($trial) {
            $trial->update([
                'public_app_url' => config('app.url'),
                'endpoint_url' => $readiness['endpoint_url'],
                'checklist_json' => $checklist,
            ]);
        }

        $latestSnapshot = $this->latestSnapshot($device);

        return [
            'trial' => $trial?->refresh(),
            'readiness' => $readiness,
            'checklist' => $trial?->checklist_json ?? $checklist,
            'heartbeat_verified' => $trial?->heartbeat_verified_at !== null,
            'full_snapshot_verified' => $trial?->full_snapshot_verified_at !== null,
            'latest_snapshot' => $latestSnapshot,
            'latest_snapshot_quality' => $this->snapshotQuality($latestSnapshot),
        ];
    }

    public function markPreflightReviewed(PushMonitoringFieldTrial $trial): PushMonitoringFieldTrial
    {
        $trial->update([
            'status' => 'ready',
            'preflight_passed_at' => now(),
            'last_error' => null,
            'checklist_json' => $this->setChecklist($trial->checklist_json ?? [], [
                'public_https_url_ready',
                'app_url_public_domain',
                'rollback_steps_reviewed',
            ], true),
        ]);

        return $trial->refresh();
    }

    public function recordHeartbeatVerification(PushMonitoringFieldTrial $trial): PushMonitoringFieldTrial
    {
        $device = $trial->mikrotikDevice;
        $snapshot = $this->latestSnapshot($device);

        if (
            ! $snapshot
            || ! $device->last_push_seen_at
            || $snapshot->received_at?->lt(now()->subDay())
            || $device->last_push_seen_at?->lt(now()->subDay())
        ) {
            $trial->update([
                'status' => 'failed',
                'last_error' => 'No recent local push snapshot was found for heartbeat verification.',
            ]);

            return $trial->refresh();
        }

        $trial->update([
            'status' => 'heartbeat_verified',
            'heartbeat_verified_at' => now(),
            'last_snapshot_id' => $snapshot->id,
            'last_error' => null,
            'checklist_json' => $this->setChecklist($trial->checklist_json ?? [], [
                'heartbeat_run_manually',
                'snapshot_received',
            ], true),
        ]);

        return $trial->refresh();
    }

    public function recordFullSnapshotVerification(PushMonitoringFieldTrial $trial): PushMonitoringFieldTrial
    {
        $snapshot = $this->latestSnapshot($trial->mikrotikDevice);

        if (! $snapshot || ! $this->hasFullSnapshotEvidence($snapshot)) {
            $trial->update([
                'status' => 'failed',
                'last_error' => 'Latest local push snapshot does not contain richer interface, bridge, ARP, or DHCP evidence.',
            ]);

            return $trial->refresh();
        }

        $trial->update([
            'status' => 'full_snapshot_verified',
            'script_mode' => 'full_snapshot',
            'full_snapshot_verified_at' => now(),
            'last_snapshot_id' => $snapshot->id,
            'last_error' => null,
            'checklist_json' => $this->setChecklist($trial->checklist_json ?? [], [
                'full_snapshot_tested',
            ], true),
        ]);

        return $trial->refresh();
    }

    public function markRolledBack(PushMonitoringFieldTrial $trial, ?string $notes = null): PushMonitoringFieldTrial
    {
        $trial->update([
            'status' => 'rolled_back',
            'rolled_back_at' => now(),
            'notes' => $this->notes($trial, $notes),
            'checklist_json' => $this->setChecklist($trial->checklist_json ?? [], [
                'rollback_steps_reviewed',
            ], true),
        ]);

        return $trial->refresh();
    }

    public function markCompleted(PushMonitoringFieldTrial $trial, ?string $notes = null): PushMonitoringFieldTrial
    {
        $trial->update([
            'status' => 'completed',
            'completed_at' => now(),
            'notes' => $this->notes($trial, $notes),
        ]);

        return $trial->refresh();
    }

    public function updateNotes(PushMonitoringFieldTrial $trial, ?string $notes): PushMonitoringFieldTrial
    {
        $trial->update([
            'notes' => $notes,
        ]);

        return $trial->refresh();
    }

    public function setChecklistItem(PushMonitoringFieldTrial $trial, string $key, bool $complete): PushMonitoringFieldTrial
    {
        $trial->update([
            'checklist_json' => $this->setChecklist($trial->checklist_json ?? [], [$key], $complete),
        ]);

        return $trial->refresh();
    }

    public function checklist(MikrotikDevice $device, PushMonitoringFieldTrial $trial, ?array $readiness = null): array
    {
        $readiness ??= $this->readiness->evaluate($device);
        $existing = collect($trial->checklist_json ?? [])->keyBy('key');
        $endpointReady = collect($readiness['checks'])->firstWhere('key', 'endpoint_reachability')['status'] ?? 'fail';
        $httpsReady = collect($readiness['checks'])->firstWhere('key', 'https')['status'] ?? 'warn';
        $tokenReady = collect($readiness['checks'])->firstWhere('key', 'push_token')['status'] ?? 'fail';
        $tokenFresh = collect($readiness['checks'])->firstWhere('key', 'token_rotation')['status'] ?? 'warn';

        return collect([
            ['key' => 'public_https_url_ready', 'label' => 'Public HTTPS URL ready', 'complete' => $endpointReady === 'pass' && $httpsReady === 'pass'],
            ['key' => 'app_url_public_domain', 'label' => 'Endpoint uses a public domain', 'complete' => $endpointReady === 'pass'],
            ['key' => 'push_monitoring_enabled', 'label' => 'Push monitoring enabled', 'complete' => $tokenReady === 'pass'],
            ['key' => 'token_generated_rotated', 'label' => 'Token generated or rotated', 'complete' => $tokenReady === 'pass' && $tokenFresh === 'pass'],
            ['key' => 'heartbeat_script_copied', 'label' => 'Basic heartbeat script copied', 'complete' => false],
            ['key' => 'heartbeat_run_manually', 'label' => 'Heartbeat manually run once on MikroTik', 'complete' => $trial->heartbeat_verified_at !== null],
            ['key' => 'snapshot_received', 'label' => 'Snapshot received in MACHO APP', 'complete' => $trial->heartbeat_verified_at !== null],
            ['key' => 'scheduler_added_manual', 'label' => 'Optional scheduler added manually after stable run', 'complete' => false],
            ['key' => 'full_snapshot_tested', 'label' => 'Full snapshot tested only after heartbeat', 'complete' => $trial->full_snapshot_verified_at !== null],
            ['key' => 'rollback_steps_reviewed', 'label' => 'Rollback steps reviewed', 'complete' => false],
        ])->map(function (array $item) use ($existing) {
            if ($existing->has($item['key'])) {
                $item['complete'] = (bool) ($existing[$item['key']]['complete'] ?? $item['complete']);
            }

            return $item;
        })->values()->all();
    }

    public function latestSnapshot(MikrotikDevice $device): ?MikrotikPushSnapshot
    {
        return $device->pushSnapshots()->latest('received_at')->first();
    }

    public function snapshotQuality(?MikrotikPushSnapshot $snapshot): array
    {
        $payload = $snapshot?->payload_json ?? [];
        $counts = [
            'interfaces' => count($this->rows($payload, 'interfaces')),
            'bridge_hosts' => count($this->rows($payload, 'bridge_hosts')),
            'arp_entries' => count($this->rows($payload, 'arp_entries')),
            'dhcp_leases' => count($this->rows($payload, 'dhcp_leases')),
        ];

        return [
            'mode' => array_sum($counts) > 0 ? 'full_snapshot' : ($snapshot ? 'heartbeat' : 'none'),
            'counts' => $counts,
        ];
    }

    public function hasFullSnapshotEvidence(MikrotikPushSnapshot $snapshot): bool
    {
        return array_sum($this->snapshotQuality($snapshot)['counts']) > 0;
    }

    private function setChecklist(array $checklist, array $keys, bool $complete): array
    {
        return collect($checklist)
            ->map(function (array $item) use ($keys, $complete) {
                if (in_array($item['key'] ?? '', $keys, true)) {
                    $item['complete'] = $complete;
                }

                return $item;
            })
            ->values()
            ->all();
    }

    private function rows(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function notes(PushMonitoringFieldTrial $trial, ?string $notes): ?string
    {
        return $notes !== null ? $notes : $trial->notes;
    }
}
