<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes monitoring history older than the configured retention windows.
 * Runs across every account as platform maintenance.
 */
class MonitoringDataPruner
{
    private const BATCH = 1000;

    /** @return array<string, int> Rows removed per table. */
    public function prune(): array
    {
        return [
            'fault_alert_deliveries' => $this->deleteOlder('fault_alert_deliveries', 'fault_alert_deliveries', 'created_at',
                fn (Builder $query) => $query->where('status', '!=', 'pending')),
            'fault_detections' => $this->deleteOlder('fault_detections', 'faults', 'created_at',
                fn (Builder $query) => $query->where('status', '!=', 'open')),
            'network_fault_events' => $this->deleteOlder('network_fault_events', 'faults', 'resolved_at',
                fn (Builder $query) => $query->where('status', 'resolved')),
            'mikrotik_push_snapshots' => $this->deleteOlder('mikrotik_push_snapshots', 'push_snapshots', 'received_at'),
            'mikrotik_pull_monitoring_runs' => $this->deleteOlder('mikrotik_pull_monitoring_runs', 'pull_runs', 'created_at',
                fn (Builder $query) => $query->where('status', '!=', 'running')),
            'events' => $this->deleteOlder('events', 'events', 'created_at'),
            'free_scan_attempts' => $this->deleteOlder('free_scan_attempts', 'scan_attempts', 'created_at'),
            'device_observations' => $this->deleteOlder('device_observations', 'device_observations', 'last_seen_at'),
            'scan_results' => $this->deleteOlder('scan_results', 'scan_results', 'created_at', function (Builder $query) {
                $latestPerGateway = DB::table('scan_results')
                    ->where('scan_status', 'success')
                    ->groupBy('mikrotik_device_id')
                    ->selectRaw('max(id) as id');
                $openFaultScans = DB::table('fault_detections')
                    ->where('status', 'open')
                    ->whereNotNull('scan_result_id')
                    ->select('scan_result_id');

                $query->whereNotIn('id', DB::query()->fromSub($latestPerGateway, 'latest')->select('id'))
                    ->whereNotIn('id', $openFaultScans);
            }),
        ];
    }

    private function deleteOlder(string $table, string $setting, string $column, ?Closure $scope = null): int
    {
        $days = (int) config("monitoring.retention.{$setting}", 0);

        if ($days <= 0) {
            return 0;
        }

        $cutoff = now()->subDays($days);
        $deleted = 0;

        do {
            $query = DB::table($table)->where($column, '<', $cutoff);
            $scope && $scope($query);
            $ids = $query->orderBy('id')->limit(self::BATCH)->pluck('id');

            if ($ids->isNotEmpty()) {
                $deleted += DB::table($table)->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === self::BATCH);

        return $deleted;
    }
}
