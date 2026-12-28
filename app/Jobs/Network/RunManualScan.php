<?php

namespace App\Jobs\Network;

use App\Models\MikrotikDevice;
use App\Services\AlertService;
use App\Services\FreeScanService;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Throwable;

class RunManualScan extends RouterScanJob
{
    public function __construct(
        int $accountId,
        int $deviceId,
        public readonly ?string $ipAddress = null,
        public readonly ?string $userAgent = null,
    ) {
        parent::__construct($accountId, $deviceId);
    }

    public static function fromRequest(MikrotikDevice $device, Request $request): self
    {
        return new self((int) $device->account_id, (int) $device->getKey(), $request->ip(), $request->userAgent());
    }

    public static function failureMessage(MikrotikDevice $device, array $result): string
    {
        $message = $result['safe_message'] ?? $result['message'] ?? 'Free scan failed.';
        $details = array_filter([
            $result['error_code'] ?? null,
            $result['stage'] ?? null,
        ]);

        if ($details !== []) {
            return "Scan for APs failed for {$device->name} (gateway ID {$device->id}): {$message} ["
                .implode(' / ', $details)
                .']';
        }

        return $message;
    }

    protected function scan(MikrotikDevice $device): ?array
    {
        $request = Request::create('/jobs/network/manual-scan', 'POST', [], [], [], array_filter([
            'REMOTE_ADDR' => $this->ipAddress,
            'HTTP_USER_AGENT' => $this->userAgent,
        ]));

        $result = app(FreeScanService::class)->runFieldTrial($request, $device);

        if (! ($result['success'] ?? false) && ! ($result['alert_created'] ?? false)) {
            $this->alert($device, self::failureMessage($device, $result));
        }

        return $result;
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->runAs($this->accountId, function (): void {
            $device = MikrotikDevice::query()->where('account_id', $this->accountId)->find($this->deviceId);

            if ($device !== null) {
                $this->alert($device, "Scan for APs failed for {$device->name} (gateway ID {$device->id}). Try again.");
            }
        });
    }

    private function alert(MikrotikDevice $device, string $message): void
    {
        app(AlertService::class)->createAlert(
            $device->account_id,
            $device->site_id,
            'ap_scan_failed',
            'warning',
            'AP scan failed',
            $message,
            $device->id,
            'MikrotikDevice',
            $device->id
        );
    }
}
