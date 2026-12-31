<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceObservation extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'scan_result_id',
        'mac_address',
        'ip_address',
        'hostname',
        'vendor',
        'bridge_interface',
        'device_category',
        'confidence_score',
        'confidence_band',
        'evidence_json',
        'reasons_json',
        'first_seen_at',
        'last_seen_at',
        'seen_count',
        'missed_count',
        'source',
    ];

    protected $casts = [
        'evidence_json' => 'array',
        'reasons_json' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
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

    public function isHighConfidence(): bool
    {
        return $this->confidence_band === 'High';
    }
}
