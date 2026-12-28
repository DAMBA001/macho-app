<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AccessPoint extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'name',
        'mac_address',
        'vendor',
        'location',
        'notes',
        'status',
        'confirmed',
        'manually_added',
        'replaced_by_ap_id',
        'old_mac_address',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'confirmed'      => 'boolean',
        'manually_added' => 'boolean',
        'first_seen_at'  => 'datetime',
        'last_seen_at'   => 'datetime',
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

    // The AP that replaced this one (if it was swapped out)
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(AccessPoint::class, 'replaced_by_ap_id');
    }

    // The chain node entry (this AP's position in a chain)
    public function chainNode(): HasOne
    {
        return $this->hasOne(ChainNode::class);
    }

    // ── SCOPES ─────────────────────────────────────────────────

    public function scopeOnline($query)
    {
        return $query->where('status', 'online');
    }

    public function scopeMissing($query)
    {
        return $query->where('status', 'missing');
    }

    public function scopeConfirmed($query)
    {
        return $query->where('confirmed', true);
    }

    // ── HELPERS ────────────────────────────────────────────────

    public function isOnline(): bool
    {
        return $this->status === 'online';
    }

    public function isMissing(): bool
    {
        return $this->status === 'missing';
    }

    public function isReplaced(): bool
    {
        return $this->status === 'replaced';
    }
}
