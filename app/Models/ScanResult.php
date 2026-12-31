<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ScanResult extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'scan_type',
        'scan_status',
        'started_at',
        'finished_at',
        'duration_ms',
        'raw_summary_json',
        'error_message',
    ];

    protected $casts = [
        'started_at'       => 'datetime',
        'finished_at'      => 'datetime',
        'raw_summary_json' => 'array',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    // One scan → one gateway health snapshot
    public function gatewayHealth(): HasOne
    {
        return $this->hasOne(GatewayHealth::class);
    }

    // One scan → many detected MAC addresses
    public function detectedDevices(): HasMany
    {
        return $this->hasMany(DetectedDevice::class);
    }

    public function deviceObservations(): HasMany
    {
        return $this->hasMany(DeviceObservation::class);
    }

    // One scan → one or more fault diagnoses
    public function faultDetections(): HasMany
    {
        return $this->hasMany(FaultDetection::class);
    }

    public function networkFaultEvents(): HasMany
    {
        return $this->hasMany(NetworkFaultEvent::class);
    }

    // ── HELPERS ────────────────────────────────────────────────

    public function wasSuccessful(): bool
    {
        return $this->scan_status === 'success';
    }

    public function wasBlocked(): bool
    {
        return $this->scan_status === 'blocked';
    }
}
