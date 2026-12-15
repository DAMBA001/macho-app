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
        $raw = $scanResult->raw_summary_json ?? [];
        $rawDevices = collect($raw['detected_devices'] ?? [])
            ->keyBy(fn (array $device) => $this->normalizeMac((string) ($device['mac_address'] ?? '')));
        $macEvidence = collect($raw['mac_evidence'] ?? [])->mapWithKeys(fn ($v, $k) => [$this->normalizeMac((string) $k) => is_array($v) ? $v : []]);
        $neighborEvidence = collect($raw['neighbor_evidence'] ?? [])->mapWithKeys(fn ($v, $k) => [$this->normalizeMac((string) $k) => is_array($v) ? $v : []]);
        $manufacturerEvidence = collect($raw['manufacturer_evidence'] ?? [])->mapWithKeys(fn ($v, $k) => [$this->normalizeMac((string) $k) => is_array($v) ? $v : []]);

        return DB::transaction(function () use ($scanResult, $rawDevices, $macEvidence, $neighborEvidence, $manufacturerEvidence) {
            return $scanResult->detectedDevices
                ->map(function (DetectedDevice $device) use ($rawDevices, $macEvidence, $neighborEvidence, $manufacturerEvidence) {
                    $mac = $this->normalizeMac($device->mac_address);
                    $rawEvidence = $rawDevices->get($mac, []);
                    if (! isset($rawEvidence['device_type'])) {
                        $identity = app(DeviceIdentityService::class)->identify([
                            'mac_address' => $device->mac_address,
                            'vendor' => $device->vendor,
                            'source_bridge' => $device->source_bridge,
                            'source_dhcp' => $device->source_dhcp,
                            'source_arp' => $device->source_arp,
                            'bridge_interface' => $rawEvidence['bridge_interface'] ?? null,
                            'is_gateway' => $rawEvidence['is_gateway'] ?? false,
                            'dhcp_ip' => $device->dhcp_ip,
                            'dhcp_hostname' => $device->dhcp_hostname,
                            'arp_ip' => $device->arp_ip,
                            'device_category' => $device->device_category,
                        ], $macEvidence->get($mac, []), $neighborEvidence->get($mac, []), $manufacturerEvidence->get($mac, []));
                        $rawEvidence = array_merge($rawEvidence, [
                            'device_type' => $identity['device_type'],
                            'network_role' => $identity['network_role'],
                            'ownership_confidence' => $identity['ownership_confidence'],
                            'identification_confidence' => $identity['identification_confidence'],
                            'identity_signals' => $identity['signals'],
                        ]);
                    }
                    return $this->ingestDetectedDevice($device, $rawEvidence);
                })
                ->values();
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
            'identity' => [
                'device_type' => $rawEvidence['device_type'] ?? null,
                'network_role' => $rawEvidence['network_role'] ?? null,
                'ownership_confidence' => $rawEvidence['ownership_confidence'] ?? null,
                'identification_confidence' => $rawEvidence['identification_confidence'] ?? null,
                'signals' => $rawEvidence['identity_signals'] ?? [],
            ],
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
