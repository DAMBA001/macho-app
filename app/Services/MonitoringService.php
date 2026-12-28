<?php

namespace App\Services;

use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\GatewayHealth;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class MonitoringService
{
    public const ALLOWED_INTERVALS = [15, 30, 60, 360, 720, 1440];

    public function __construct(
        private PlanLimitService $planLimits,
        private AlertService $alerts,
        private FreeScanService $freeScanService,
        private MikrotikScannerService $scanner,
    ) {
    }

    public function dueDevices()
    {
        return app(TenantContext::class)->acrossAccounts(fn () => MikrotikDevice::query()
            ->where('monitoring_enabled', true)
            ->where(function ($query) {
                $query->whereNull('next_scheduled_scan_at')
                    ->orWhere('next_scheduled_scan_at', '<=', now());
            })
            ->with(['account.activeSubscription.plan', 'site'])
            ->orderBy('next_scheduled_scan_at')
            ->get());
    }

    public function runDueScans(?callable $line = null): array
    {
        $summary = [
            'scanned' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        foreach ($this->dueDevices() as $device) {
            $result = $this->runDeviceScan($device);

            if ($line) {
                $line($device->name . ': ' . $result['message']);
            }

            if (($result['status'] ?? null) === 'scanned') {
                $summary['scanned']++;
            } elseif (($result['status'] ?? null) === 'failed') {
                $summary['failed']++;
            } else {
                $summary['skipped']++;
            }
        }

        return $summary;
    }

    public function runDeviceScan(MikrotikDevice $device): array
    {
        return app(TenantContext::class)->runAs((int) $device->account_id, fn () => $this->scanDevice($device));
    }

    private function scanDevice(MikrotikDevice $device): array
    {
        $device->loadMissing(['account.activeSubscription.plan']);

        if (! $device->account || ! $this->planLimits->canUseContinuousMonitoring($device->account)) {
            $device->update(['monitoring_enabled' => false]);

            return [
                'status' => 'skipped',
                'message' => 'Skipped because the account plan does not include continuous monitoring.',
            ];
        }

        $scanData = config('services.mikrotik.scanner_mode', 'mock') === 'mock'
            ? $this->freeScanService->mockScanData($device)
            : $this->scanner->scanForAps($device);

        if (! ($scanData['success'] ?? false)) {
            $this->recordFailure($device, $scanData['message'] ?? 'Monitoring scan failed.');

            return [
                'status' => 'failed',
                'message' => $scanData['message'] ?? 'Monitoring scan failed.',
            ];
        }

        $scanResult = $this->storeScan($device, $scanData);
        app(FaultDetectionService::class)->detectForScan($scanResult);
        app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scanResult);

        Event::log(
            $device->account_id,
            $device->site_id,
            'monitoring_scan_completed',
            'info',
            'Monitoring scan completed',
            'Scheduled scan detected ' . count($scanData['detected_devices']) . ' devices from ' . $device->name . '.',
            $device->id,
            'ScanResult',
            $scanResult->id
        );

        return [
            'status' => 'scanned',
            'message' => 'Monitoring scan completed.',
            'scan_result_id' => $scanResult->id,
        ];
    }

    public function nextRunAt(MikrotikDevice $device): \Illuminate\Support\Carbon
    {
        return now()->addMinutes((int) ($device->scan_interval_minutes ?: 60));
    }

    private function storeScan(MikrotikDevice $device, array $scanData): ScanResult
    {
        return DB::transaction(function () use ($device, $scanData) {
            $scanResult = ScanResult::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'scan_type' => 'scheduled_scan',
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

            $device->update([
                'status' => 'online',
                'routeros_version' => $scanData['gateway']['routeros_version'],
                'board_name' => $scanData['gateway']['board_name'],
                'router_identity' => $scanData['gateway']['router_identity'],
                'gateway_mac' => $scanData['fingerprint']['gateway_mac'],
                'last_seen_at' => now(),
                'last_scan_at' => now(),
                'last_scheduled_scan_at' => now(),
                'next_scheduled_scan_at' => $this->nextRunAt($device),
            ]);

            return $scanResult;
        });
    }

    private function recordFailure(MikrotikDevice $device, string $message): void
    {
        DB::transaction(function () use ($device, $message) {
            $scanResult = ScanResult::create([
                'account_id' => $device->account_id,
                'site_id' => $device->site_id,
                'mikrotik_device_id' => $device->id,
                'scan_type' => 'scheduled_scan',
                'scan_status' => 'failed',
                'started_at' => now(),
                'finished_at' => now(),
                'duration_ms' => null,
                'error_message' => $message,
            ]);

            $device->update([
                'status' => 'offline',
                'last_scheduled_scan_at' => now(),
                'next_scheduled_scan_at' => $this->nextRunAt($device),
            ]);

            $event = Event::log(
                $device->account_id,
                $device->site_id,
                'monitoring_scan_failed',
                'warning',
                'Monitoring scan failed',
                $message,
                $device->id,
                'ScanResult',
                $scanResult->id
            );

            $this->alerts->createFromEvent($event);
        });
    }
}
