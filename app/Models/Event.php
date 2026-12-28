<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Event extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'event_type',
        'severity',
        'is_alert',
        'read_at',
        'title',
        'message',
        'related_type',
        'related_id',
    ];

    protected $casts = [
        'is_alert' => 'boolean',
        'read_at' => 'datetime',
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

    // ── SCOPES ─────────────────────────────────────────────────

    public function scopeCritical($query)
    {
        return $query->where('severity', 'critical');
    }

    public function scopeAlerts($query)
    {
        return $query->where('is_alert', true);
    }

    public function scopeUnread($query)
    {
        return $query->whereNull('read_at');
    }

    public function scopeForAccount($query, int $accountId)
    {
        return $query->where('account_id', $accountId);
    }

    // ── STATIC FACTORY HELPERS ─────────────────────────────────

    /**
     * Quick way to log an event from anywhere in the app.
     *
     * Usage:
     * Event::log($accountId, $siteId, 'ap_missing', 'warning',
     *            'AP Offline', 'Router 3 not seen in latest scan');
     */
    public static function log(
        int $accountId,
        int $siteId,
        string $eventType,
        string $severity,
        string $title,
        string $message,
        ?int $mikrotikDeviceId = null,
        ?string $relatedType = null,
        ?int $relatedId = null
    ): self {
        return static::create([
            'account_id'         => $accountId,
            'site_id'            => $siteId,
            'mikrotik_device_id' => $mikrotikDeviceId,
            'event_type'         => $eventType,
            'severity'           => $severity,
            'is_alert'           => false,
            'read_at'            => null,
            'title'              => $title,
            'message'            => $message,
            'related_type'       => $relatedType,
            'related_id'         => $relatedId,
        ]);
    }
}
