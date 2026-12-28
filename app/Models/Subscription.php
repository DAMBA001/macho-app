<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'plan_id',
        'status',
        'starts_at',
        'renews_at',
        'ends_at',
        'payment_provider',
        'payment_reference',
    ];

    protected $casts = [
        'starts_at'  => 'datetime',
        'renews_at'  => 'datetime',
        'ends_at'    => 'datetime',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    // ── HELPERS ────────────────────────────────────────────────

    /**
     * Is this subscription currently usable?
     */
    public function isActive(): bool
    {
        return in_array($this->status, ['active', 'trial']);
    }

    /**
     * Has this subscription expired?
     */
    public function isExpired(): bool
    {
        return in_array($this->status, ['expired', 'cancelled']);
    }

    /**
     * Shortcut: get plan limits from this subscription.
     * Usage: $subscription->plan->max_sites
     */
    public function supportsContinuousMonitoring(): bool
    {
        return $this->plan?->supports_continuous_monitoring ?? false;
    }
}
