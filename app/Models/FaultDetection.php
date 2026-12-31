<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaultDetection extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'scan_result_id',
        'chain_id',
        'fault_type',
        'severity',
        'last_working_ap_id',
        'first_missing_ap_id',
        'affected_ap_ids_json',
        'suggested_action',
        'confidence_score',
        'status',
    ];

    protected $casts = [
        'affected_ap_ids_json' => 'array',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function scanResult(): BelongsTo
    {
        return $this->belongsTo(ScanResult::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function chain(): BelongsTo
    {
        return $this->belongsTo(Chain::class);
    }

    // The last AP that was still visible before the break
    public function lastWorkingAp(): BelongsTo
    {
        return $this->belongsTo(AccessPoint::class, 'last_working_ap_id');
    }

    // The first AP that disappeared — likely where the fault starts
    public function firstMissingAp(): BelongsTo
    {
        return $this->belongsTo(AccessPoint::class, 'first_missing_ap_id');
    }

    // ── HELPERS ────────────────────────────────────────────────

    public function isCritical(): bool
    {
        return $this->severity === 'critical';
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /**
     * How many APs are affected downstream?
     */
    public function affectedApCount(): int
    {
        return count($this->affected_ap_ids_json ?? []);
    }
}
