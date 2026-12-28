<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NetworkFaultEvent extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'scan_result_id',
        'mikrotik_push_snapshot_id',
        'mikrotik_pull_monitoring_run_id',
        'source_type',
        'source_id',
        'status',
        'severity',
        'fault_type',
        'suspected_scope',
        'suspected_interface',
        'suspected_device_mac',
        'suspected_device_hostname',
        'title',
        'summary',
        'recommendation',
        'evidence_json',
        'affected_observation_count',
        'affected_high_confidence_count',
        'affected_medium_confidence_count',
        'first_detected_at',
        'last_detected_at',
        'resolved_at',
    ];

    protected $casts = [
        'evidence_json' => 'array',
        'first_detected_at' => 'datetime',
        'last_detected_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function scanResult(): BelongsTo
    {
        return $this->belongsTo(ScanResult::class);
    }

    public function mikrotikPushSnapshot(): BelongsTo
    {
        return $this->belongsTo(MikrotikPushSnapshot::class);
    }

    public function mikrotikPullMonitoringRun(): BelongsTo
    {
        return $this->belongsTo(MikrotikPullMonitoringRun::class);
    }

    public function alertDeliveries(): HasMany
    {
        return $this->hasMany(FaultAlertDelivery::class);
    }
}
