<?php

namespace App\Services;

use App\Models\Chain;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\ScanResult;
use Illuminate\Support\Collection;

class FaultDetectionService
{
    public function detectForScan(ScanResult $scanResult): Collection
    {
        if ($scanResult->scan_status !== 'success') {
            return collect();
        }

        app(AccessPointStatusService::class)->updateFromScan($scanResult);

        $chains = Chain::where('account_id', $scanResult->account_id)
            ->where('site_id', $scanResult->site_id)
            ->where('mikrotik_device_id', $scanResult->mikrotik_device_id)
            ->with('nodes.accessPoint')
            ->get();

        return $chains
            ->map(fn (Chain $chain) => $this->detectForChain($chain, $scanResult))
            ->filter()
            ->values();
    }

    public function detectForLatestScan(Chain $chain): ?FaultDetection
    {
        $scanResult = ScanResult::where('account_id', $chain->account_id)
            ->where('site_id', $chain->site_id)
            ->where('mikrotik_device_id', $chain->mikrotik_device_id)
            ->where('scan_status', 'success')
            ->latest()
            ->latest('id')
            ->first();

        if (! $scanResult) {
            return null;
        }

        return $this->detectForChain($chain, $scanResult);
    }

    public function detectForChain(Chain $chain, ScanResult $scanResult): ?FaultDetection
    {
        $chain->loadMissing('nodes.accessPoint');
        $scanResult->loadMissing('detectedDevices');

        $nodes = $chain->nodes
            ->filter(fn ($node) => $node->accessPoint !== null)
            ->values();

        if ($nodes->isEmpty()) {
            return null;
        }

        $detectedMacs = $scanResult->detectedDevices
            ->where('ignored', false)
            ->pluck('mac_address')
            ->map(fn (string $mac) => strtoupper($mac))
            ->flip();

        $firstMissingIndex = null;

        foreach ($nodes as $index => $node) {
            $mac = strtoupper($node->accessPoint->mac_address);

            if (! $detectedMacs->has($mac)) {
                $firstMissingIndex = $index;
                break;
            }
        }

        $openFaults = FaultDetection::where('account_id', $chain->account_id)
            ->where('chain_id', $chain->id)
            ->where('status', 'open')
            ->latest('id')
            ->get();

        $latestOpen = $openFaults->first();

        if ($latestOpen && $latestOpen->scan_result_id !== null && (int) $latestOpen->scan_result_id > (int) $scanResult->id) {
            return $latestOpen;
        }

        if ($firstMissingIndex === null) {
            $this->resolve($openFaults);

            if ($openFaults->isNotEmpty()) {
                Event::log(
                    $chain->account_id,
                    $chain->site_id,
                    'fault_recovered',
                    'info',
                    'Chain fault recovered',
                    $chain->name . ' is healthy again. All APs in the chain were seen in the latest scan.',
                    $chain->mikrotik_device_id,
                    'FaultDetection',
                    $latestOpen->id
                );
            }

            return FaultDetection::create([
                'account_id' => $chain->account_id,
                'site_id' => $chain->site_id,
                'mikrotik_device_id' => $chain->mikrotik_device_id,
                'scan_result_id' => $scanResult->id,
                'chain_id' => $chain->id,
                'fault_type' => 'healthy',
                'severity' => 'info',
                'last_working_ap_id' => $nodes->last()->access_point_id,
                'first_missing_ap_id' => null,
                'affected_ap_ids_json' => [],
                'suggested_action' => 'No chain fault detected. All confirmed APs in this chain were visible in the scan.',
                'confidence_score' => 100,
                'status' => 'resolved',
            ]);
        }

        $firstMissingNode = $nodes[$firstMissingIndex];
        $lastWorkingNode = $firstMissingIndex > 0 ? $nodes[$firstMissingIndex - 1] : null;
        $affectedApIds = $nodes
            ->slice($firstMissingIndex + 1)
            ->pluck('access_point_id')
            ->values()
            ->all();

        $faultType = count($affectedApIds) > 0 ? 'chain_break' : 'single_ap_missing';

        if ($firstMissingIndex === 0 && count($affectedApIds) === $nodes->count() - 1) {
            $faultType = 'all_aps_missing';
        }

        $ongoing = $latestOpen
            && $latestOpen->fault_type === $faultType
            && (int) $latestOpen->first_missing_ap_id === (int) $firstMissingNode->access_point_id
            && (int) FaultDetection::where('chain_id', $chain->id)->max('id') === (int) $latestOpen->id
                ? $latestOpen
                : null;

        if ($ongoing) {
            $this->resolve($openFaults->reject(fn (FaultDetection $fault) => $fault->is($ongoing)));
            $ongoing->update([
                'scan_result_id' => $scanResult->id,
                'last_working_ap_id' => $lastWorkingNode?->access_point_id,
                'affected_ap_ids_json' => $affectedApIds,
                'suggested_action' => $this->suggestedAction($lastWorkingNode?->accessPoint?->name, $firstMissingNode->accessPoint->name),
            ]);

            return $ongoing;
        }

        $this->resolve($openFaults);

        $faultDetection = FaultDetection::create([
            'account_id' => $chain->account_id,
            'site_id' => $chain->site_id,
            'mikrotik_device_id' => $chain->mikrotik_device_id,
            'scan_result_id' => $scanResult->id,
            'chain_id' => $chain->id,
            'fault_type' => $faultType,
            'severity' => $faultType === 'single_ap_missing' ? 'warning' : 'critical',
            'last_working_ap_id' => $lastWorkingNode?->access_point_id,
            'first_missing_ap_id' => $firstMissingNode->access_point_id,
            'affected_ap_ids_json' => $affectedApIds,
            'suggested_action' => $this->suggestedAction($lastWorkingNode?->accessPoint?->name, $firstMissingNode->accessPoint->name),
            'confidence_score' => 90,
            'status' => 'open',
        ]);

        $event = Event::log(
            $chain->account_id,
            $chain->site_id,
            $faultType === 'single_ap_missing' ? 'ap_missing' : 'chain_break',
            $faultDetection->severity,
            $faultType === 'single_ap_missing' ? 'AP missing' : 'Chain break detected',
            $faultDetection->suggested_action,
            $chain->mikrotik_device_id,
            'FaultDetection',
            $faultDetection->id
        );

        app(AlertService::class)->createFromEvent($event);

        return $faultDetection;
    }

    private function resolve(Collection $faults): void
    {
        if ($faults->isEmpty()) {
            return;
        }

        FaultDetection::whereKey($faults->pluck('id')->all())->update(['status' => 'resolved']);
    }

    private function suggestedAction(?string $lastWorkingApName, string $firstMissingApName): string
    {
        if ($lastWorkingApName) {
            return "Check power, cable, PoE, radio link, or placement between {$lastWorkingApName} and {$firstMissingApName}.";
        }

        return "Check the first AP connection from the MikroTik gateway to {$firstMissingApName}.";
    }
}
