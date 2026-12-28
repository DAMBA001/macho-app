<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushMonitoringFieldTrial extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'status',
        'public_app_url',
        'endpoint_url',
        'planned_interval_minutes',
        'script_mode',
        'preflight_passed_at',
        'heartbeat_verified_at',
        'full_snapshot_verified_at',
        'rolled_back_at',
        'completed_at',
        'last_snapshot_id',
        'last_error',
        'notes',
        'checklist_json',
    ];

    protected $casts = [
        'checklist_json' => 'array',
        'preflight_passed_at' => 'datetime',
        'heartbeat_verified_at' => 'datetime',
        'full_snapshot_verified_at' => 'datetime',
        'rolled_back_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function lastSnapshot(): BelongsTo
    {
        return $this->belongsTo(MikrotikPushSnapshot::class, 'last_snapshot_id');
    }
}
