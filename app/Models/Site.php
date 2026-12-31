<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'name',
        'location',
        'description',
        'status',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function mikrotikDevices(): HasMany
    {
        return $this->hasMany(MikrotikDevice::class);
    }

    public function accessPoints(): HasMany
    {
        return $this->hasMany(AccessPoint::class);
    }

    public function chains(): HasMany
    {
        return $this->hasMany(Chain::class);
    }

    public function scanResults(): HasMany
    {
        return $this->hasMany(ScanResult::class);
    }

    public function deviceObservations(): HasMany
    {
        return $this->hasMany(DeviceObservation::class);
    }

    public function mikrotikPushSnapshots(): HasMany
    {
        return $this->hasMany(MikrotikPushSnapshot::class);
    }

    public function mikrotikPullMonitoringRuns(): HasMany
    {
        return $this->hasMany(MikrotikPullMonitoringRun::class);
    }

    public function networkFaultEvents(): HasMany
    {
        return $this->hasMany(NetworkFaultEvent::class);
    }

    public function faultNotificationRules(): HasMany
    {
        return $this->hasMany(FaultNotificationRule::class);
    }

    public function faultAlertDeliveries(): HasMany
    {
        return $this->hasMany(FaultAlertDelivery::class);
    }

    public function pushMonitoringFieldTrials(): HasMany
    {
        return $this->hasMany(PushMonitoringFieldTrial::class);
    }
}
