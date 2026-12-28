<?php

namespace App\Jobs\Network;

use App\Models\MikrotikDevice;
use App\Services\MikrotikPullMonitoringService;

class RunPullMonitoringScan extends RouterScanJob
{
    protected function scan(MikrotikDevice $device): ?array
    {
        if (! $device->pull_monitoring_enabled || $device->pull_monitoring_next_run_at?->isFuture()) {
            return null;
        }

        return app(MikrotikPullMonitoringService::class)->runDevice($device);
    }
}
