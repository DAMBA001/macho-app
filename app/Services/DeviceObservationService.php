<?php

namespace App\Services;

use App\Models\DetectedDevice;
use App\Models\DeviceObservation;
use App\Models\ScanResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeviceObservationService
{
    public function ingestScanResult(ScanResult $scanResult): Collection
    {
        $scanResult->loadMissing('detectedDevices');
        $rawDevices = collect($scanResult->raw_summary_json['detected_devices'] ?? [])
            ->keyBy(fn (array $device) => $this->normalizeMac((string) ($device['mac_address'] ?? '')));

        return DB::transaction(function () use ($scanResult, $rawDevices) {
            $gatewayObservations = fn () => DeviceObservation::query()
                ->where('account_id', $scanResult->account_id)
                ->where('site_id', $scanResult->site_id)
                ->where('mikrotik_device_id', $scanResult->mikrotik_device_id);
            $alreadyIngested = $gatewayObservations()->where('scan_result_id', '>=', $scanResult->id)->exists();

            $ingested = $scanResult->detectedDevices
                ->map(fn (DetectedDevice $device) => $this->ingestDetectedDevice($device, $rawDevices->get($this->normalizeMac($device->mac_address), [])))
                ->values();

            if (! $alreadyIngested && $ingested->isNotEmpty()) {
                $gatewayObservations()
                    ->whereNotIn('id', $ingested->pluck('id'))
                    ->update(['missed_count' => DB::raw('coalesce(missed_count, 0) + 1')]);
            }

            return $ingested;
        });
    }

    public function ingestDetectedDevice(DetectedDevice $device, array $rawEvidence = []): DeviceObservation
    {
        $device->loadMissing('scanResult');
        $mac = $this->normalizeMac($device->mac_address);
        $observedAt = $device->last_seen_at
            ?? $device->scanResult?->finished_at
            ?? $device->scanResult?->created_at
            ?? now();
        $bridgeInterface = $rawEvidence['bridge_interface'] ?? null;
        $evidence = [
            'source_bridge' => $device->source_bridge,
            'source_dhcp' => $device->source_dhcp,
            'source_arp' => $device->source_arp,
            'dhcp_ip' => $device->dhcp_ip,
            'arp_ip' => $device->arp_ip,
            'bridge_interface' => $bridgeInterface,
            'scan_result_id' => $device->scan_result_id,
        ];
        $reasons = [
            'reasons' => $device->detection_reasons ?? [],
            'warnings' => $device->detection_warnings ?? [],
        ];

        $observation = DeviceObservation::firstOrNew([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->mikrotik_device_id,
            'mac_address' => $mac,
        ]);

        $isNew = ! $observation->exists;
        $alreadyCountedThisScan = ! $isNew
            && $observation->scan_result_id !== null
            && (int) $observation->scan_result_id === (int) $device->scan_result_id;

        if ($isNew) {
            $observation->first_seen_at = $observedAt;
            $observation->seen_count = 0;
        }

        $observation->fill([
            'scan_result_id' => $device->scan_result_id,
            'ip_address' => $device->dhcp_ip ?: $device->arp_ip,
            'hostname' => $device->dhcp_hostname,
            'vendor' => $device->vendor,
            'bridge_interface' => $bridgeInterface,
            'device_category' => $device->device_category,
            'confidence_score' => $device->confidence_score,
            'confidence_band' => $this->confidenceBand($device->confidence_score),
            'evidence_json' => $evidence,
            'reasons_json' => $reasons,
            'last_seen_at' => $observedAt,
            'missed_count' => 0,
            'source' => 'scan_result',
        ]);

        if (! $alreadyCountedThisScan) {
            $observation->seen_count = (int) $observation->seen_count + 1;
        }

        $observation->save();

        return $observation;
    }

    public function confidenceBand(?int $score): ?string
    {
        if ($score === null) {
            return null;
        }

        if ($score >= 70) {
            return 'High';
        }

        if ($score >= 50) {
            return 'Medium';
        }

        return 'Low';
    }

    public function normalizeMac(string $mac): string
    {
        $hex = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', $mac) ?? '');

        if (strlen($hex) !== 12) {
            return strtoupper($mac);
        }

        return implode(':', str_split($hex, 2));
    }
}
