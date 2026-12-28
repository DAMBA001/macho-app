<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Chain extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'name',
        'description',
        'sort_order',
        'status',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    // All nodes in this chain, ordered by position (1 = closest to MikroTik)
    public function nodes(): HasMany
    {
        return $this->hasMany(ChainNode::class)->orderBy('position');
    }

    public function faultDetections(): HasMany
    {
        return $this->hasMany(FaultDetection::class);
    }

    public function latestFaultDetection(): HasOne
    {
        return $this->hasOne(FaultDetection::class)->latestOfMany();
    }

    // ── HELPERS ────────────────────────────────────────────────

    /**
     * Get APs in this chain in physical order (position 1 first).
     * Returns a collection of AccessPoint models.
     */
    public function getOrderedAccessPoints()
    {
        return $this->nodes()
            ->with('accessPoint')
            ->get()
            ->pluck('accessPoint');
    }
}
