<?php

namespace App\Services;

use App\Models\MikrotikDevice;
use App\Models\MikrotikPullMonitoringRun;
use App\Models\ScanResult;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MikrotikPullMonitoringService
{
    public const ALLOWED_INTERVALS = [15, 30, 60, 360, 1440];

    public function __construct(
        private readonly FreeScanService $freeScanService
    ) {
    }

    public function dueDevices(?int $limit = null, ?int $deviceId = null): EloquentCollection
    {
        $query = MikrotikDevice::query()
            ->where('pull_monitoring_enabled', true)
            ->where(function ($query) {
                $query->whereNull('pull_monitoring_next_run_at')
                    ->orWhere('pull_monitoring_next_run_at', '<=', now());
            })
            ->with(['account', 'site'])
            ->orderBy('pull_monitoring_next_run_at');

        if ($deviceId !== null) {
            $query->whereKey($deviceId);
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        return app(TenantContext::class)->acrossAccounts(fn () => $query->get());
    }

    public function runDue(?int $limit = 10, ?int $deviceId = null, bool $dryRun = false, ?callable $line = null): array
    {
        $summary = [
            'succeeded' => 0,
            'failed' => 0,
            'skipped' => 0,
            'dry_run' => 0,
        ];

        foreach ($this->dueDevices($limit, $deviceId) as $device) {
            if ($dryRun) {
                $summary['dry_run']++;
                $line && $line($device->name . ': due for scheduled pull monitoring.');
                continue;
            }

            $result = $this->runDevice($device);
            $summary[$result['status'] === 'succeeded' ? 'succeeded' : $result['status']]++;
            $line && $line($device->name . ': ' . $result['message']);
        }

        return $summary;
    }

    public function runDevice(MikrotikDevice $device, bool $dryRun = false): array
    {
        return app(TenantContext::class)->runAs((int) $device->account_id, fn () => $this->monitorDevice($device, $dryRun));
    }

    private function monitorDevice(MikrotikDevice $device, bool $dryRun): array
    {
        $device->refresh();

        if ($dryRun) {
            return [
                'status' => 'dry_run',
                'message' => 'Dry run only; no scan was started.',
            ];
        }

        if (! $device->pull_monitoring_enabled) {
            return $this->recordSkipped($device, 'Pull monitoring is disabled for this gateway.', 'disabled');
        }

        if (! app(PlanLimitService::class)->allows($device->account, 'continuous_monitoring')) {
            $message = 'Skipped because the account plan does not include continuous monitoring.';
            $device->update([
                'pull_monitoring_enabled' => false,
                'pull_monitoring_next_run_at' => null,
                'pull_monitoring_last_status' => 'disabled',
                'pull_monitoring_last_error' => $message,
            ]);

            return ['status' => 'skipped', 'message' => $message];
        }

        if (! $this->hasMinimumConnectionSettings($device)) {
            return $this->recordSkipped($device, 'Skipped because host, port, or username is missing.', 'missing_connection_settings');
        }

        $startedAt = now();
        $run = MikrotikPullMonitoringRun::create([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'status' => 'running',
            'started_at' => $startedAt,
            'scanner_mode' => config('services.mikrotik.scanner_mode', 'mock'),
        ]);

        $request = Request::create('/artisan/macho/pull-monitoring', 'POST', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'macho:scheduled-pull-monitoring',
        ]);

        $result = $this->freeScanService->runScheduledPull($request, $device);
        $finishedAt = now();
        $durationMs = max(0, (int) round($startedAt->diffInMilliseconds($finishedAt)));

        if (! ($result['success'] ?? false)) {
            $message = $this->safeMessage($result);
            $errorCode = $result['error_code'] ?? 'scanner_failed';

            DB::transaction(function () use ($device, $run, $finishedAt, $durationMs, $message, $errorCode) {
                $run->update([
                    'status' => 'failed',
                    'finished_at' => $finishedAt,
                    'duration_ms' => $durationMs,
                    'error_code' => $errorCode,
                    'error_message' => $message,
                ]);

                $device->update([
                    'pull_monitoring_last_run_at' => $finishedAt,
                    'pull_monitoring_next_run_at' => $this->nextRunAt($device),
                    'pull_monitoring_last_status' => 'failed',
                    'pull_monitoring_last_error' => $message,
                    'pull_monitoring_consecutive_failures' => (int) $device->pull_monitoring_consecutive_failures + 1,
                ]);
            });

            app(NetworkFaultIntelligenceService::class)->analyzePullMonitoringRun($run->refresh());

            return [
                'status' => 'failed',
                'message' => $message,
                'run_id' => $run->id,
            ];
        }

        $scanResult = ScanResult::with(['gatewayHealth', 'detectedDevices'])->find($result['scan_result_id']);
        $detectedCount = $scanResult?->detectedDevices?->count() ?? 0;
        $apCandidateCount = $scanResult?->detectedDevices
            ? $scanResult->detectedDevices->whereIn('device_category', ['likely_ap', 'possible_ap'])->count()
            : 0;

        DB::transaction(function () use ($device, $run, $finishedAt, $durationMs, $scanResult, $detectedCount, $apCandidateCount) {
            $run->update([
                'scan_result_id' => $scanResult?->id,
                'status' => 'succeeded',
                'finished_at' => $finishedAt,
                'duration_ms' => $durationMs,
                'detected_device_count' => $detectedCount,
                'ap_candidate_count' => $apCandidateCount,
                'gateway_health_status' => $scanResult?->gatewayHealth?->status,
            ]);

            $device->update([
                'pull_monitoring_last_run_at' => $finishedAt,
                'pull_monitoring_next_run_at' => $this->nextRunAt($device),
                'pull_monitoring_last_status' => 'succeeded',
                'pull_monitoring_last_error' => null,
                'pull_monitoring_consecutive_failures' => 0,
            ]);
        });

        app(NetworkFaultIntelligenceService::class)->analyzePullMonitoringRun($run->refresh());

        return [
            'status' => 'succeeded',
            'message' => 'Scheduled pull scan completed.',
            'run_id' => $run->id,
            'scan_result_id' => $scanResult?->id,
        ];
    }

    public function nextRunAt(MikrotikDevice $device): Carbon
    {
        return now()->addMinutes((int) ($device->pull_monitoring_interval_minutes ?: 60));
    }

    private function recordSkipped(MikrotikDevice $device, string $message, string $code): array
    {
        $now = now();

        DB::transaction(function () use ($device, $message, $code, $now) {
            $run = MikrotikPullMonitoringRun::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'status' => 'skipped',
                'started_at' => $now,
                'finished_at' => $now,
                'duration_ms' => 0,
                'error_code' => $code,
                'error_message' => $message,
                'scanner_mode' => config('services.mikrotik.scanner_mode', 'mock'),
            ]);

            $device->update([
                'pull_monitoring_last_run_at' => $now,
                'pull_monitoring_next_run_at' => $this->nextRunAt($device),
                'pull_monitoring_last_status' => 'skipped',
                'pull_monitoring_last_error' => $message,
            ]);

            app(NetworkFaultIntelligenceService::class)->analyzePullMonitoringRun($run);
        });

        return [
            'status' => 'skipped',
            'message' => $message,
        ];
    }

    private function hasMinimumConnectionSettings(MikrotikDevice $device): bool
    {
        return filled($device->host)
            && filled($device->username)
            && (int) $device->ssh_port > 0;
    }

    private function safeMessage(array $result): string
    {
        $message = (string) ($result['safe_message'] ?? $result['message'] ?? 'Scheduled pull scan failed.');
        $message = preg_replace('/(password|token|secret)\s*[=:]\s*\S+/i', '$1=[redacted]', $message) ?? $message;

        return Str::limit($message, 500, '');
    }
}
