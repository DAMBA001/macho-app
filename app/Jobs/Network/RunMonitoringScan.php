<?php

namespace App\Jobs\Network;

use App\Models\MikrotikDevice;
use App\Services\MonitoringService;

class RunMonitoringScan extends RouterScanJob
{
    protected function scan(MikrotikDevice $device): ?array
    {
        if (! $device->monitoring_enabled || $device->next_scheduled_scan_at?->isFuture()) {
            return null;
        }

        return app(MonitoringService::class)->runDeviceScan($device);
    }
}
