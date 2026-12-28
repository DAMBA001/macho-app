<?php

namespace App\Services;

use App\Models\AccessPoint;
use App\Models\ScanResult;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class AccessPointStatusService
{
    public function __construct(private readonly DeviceObservationService $observations) {}

    public function updateFromScan(ScanResult $scan): void
    {
        if ($scan->scan_status !== 'success') {
            return;
        }

        app(TenantContext::class)->runAs((int) $scan->account_id, function () use ($scan) {
            $scan->loadMissing(['detectedDevices', 'gatewayHealth']);

            if (in_array($scan->gatewayHealth?->status, ['offline', 'unreachable'], true)) {
                return;
            }

            $this->apply(
                (int) $scan->account_id,
                (int) $scan->site_id,
                (int) $scan->mikrotik_device_id,
                $scan->detectedDevices->pluck('mac_address'),
                $scan->finished_at ?? $scan->created_at ?? now(),
            );
        });
    }

    public function apply(int $accountId, int $siteId, int $deviceId, Collection $seenMacs, CarbonInterface $seenAt): void
    {
        $seen = $seenMacs->mapWithKeys(fn ($mac) => [$this->observations->normalizeMac((string) $mac) => true]);

        app(TenantContext::class)->runAs($accountId, function () use ($accountId, $siteId, $deviceId, $seen, $seenAt) {
            AccessPoint::query()
                ->where('account_id', $accountId)
                ->where('site_id', $siteId)
                ->where('mikrotik_device_id', $deviceId)
                ->where('confirmed', true)
                ->where('status', '!=', 'replaced')
                ->get()
                ->each(function (AccessPoint $accessPoint) use ($seen, $seenAt) {
                    if ($accessPoint->last_seen_at?->gt($seenAt)) {
                        return;
                    }

                    if ($seen->has($this->observations->normalizeMac((string) $accessPoint->mac_address))) {
                        $accessPoint->update([
                            'status' => 'online',
                            'first_seen_at' => $accessPoint->first_seen_at ?? $seenAt,
                            'last_seen_at' => $seenAt,
                        ]);
                    } elseif ($accessPoint->status !== 'missing') {
                        $accessPoint->update(['status' => 'missing']);
                    }
                });
        });
    }
}
