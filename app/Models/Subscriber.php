<?php

namespace App\Models;

use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Models\Concerns\BelongsToAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Subscriber extends Model
{
    use BelongsToAccount, HasFactory, SoftDeletes;

    protected $fillable = [
        'account_id',
        'package_id',
        'site_id',
        'mikrotik_device_id',
        'type',
        'status',
        'account_number',
        'username',
        'access_password',
        'name',
        'phone',
        'email',
        'address',
        'static_ip',
        'mac_address',
        'expires_at',
        'grace_until',
        'paused_at',
        'paused_until',
        'blocked_at',
        'block_reason',
        'discount_type',
        'discount_value',
        'discount_ends_at',
        'data_used_bytes',
        'usage_period_started_at',
        'last_online_at',
    ];

    protected $hidden = [
        'access_password',
    ];

    protected $attributes = [
        'status' => 'active',
        'data_used_bytes' => 0,
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'integer',
            'data_used_bytes' => 'integer',
            'type' => SubscriberType::class,
            'status' => SubscriberStatus::class,
            'access_password' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'grace_until' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'paused_until' => 'immutable_datetime',
            'blocked_at' => 'immutable_datetime',
            'discount_ends_at' => 'immutable_datetime',
            'usage_period_started_at' => 'immutable_datetime',
            'last_online_at' => 'immutable_datetime',
        ];
    }

    /** Includes archived packages, which existing subscribers keep. */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id');
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class, 'mikrotik_device_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(SubscriberNote::class, 'subscriber_id');
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(ServiceExtension::class, 'subscriber_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(NetworkSession::class, 'subscriber_id');
    }

    public function accessAttempts(): HasMany
    {
        return $this->hasMany(AccessAttempt::class, 'subscriber_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'subscriber_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'subscriber_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'subscriber_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'subscriber_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'subscriber_id');
    }

    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class, 'subscriber_id');
    }

    /** When access ends, including any grace period. Null means no expiry. */
    public function accessEndsAt(): ?CarbonImmutable
    {
        if ($this->expires_at === null) {
            return null;
        }

        return $this->grace_until?->greaterThan($this->expires_at) ? $this->grace_until : $this->expires_at;
    }

    public function isExpired(?CarbonInterface $at = null): bool
    {
        $ends = $this->accessEndsAt();

        return $ends !== null && $ends->lessThanOrEqualTo($at ?? now());
    }

    public function isInGrace(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at) && ! $this->isExpired($at);
    }

    public function hasDiscount(): bool
    {
        return in_array($this->discount_type, ['percent', 'fixed'], true) && (int) $this->discount_value > 0;
    }

    public function hasActiveDiscount(?CarbonInterface $at = null): bool
    {
        return $this->hasDiscount() && ($this->discount_ends_at === null || $this->discount_ends_at->greaterThanOrEqualTo($at ?? now()));
    }

    public function hasAccess(?CarbonInterface $at = null): bool
    {
        if ($this->status !== SubscriberStatus::Active || $this->trashed()) {
            return false;
        }

        $ends = $this->accessEndsAt();

        return $ends === null || $ends->greaterThan($at ?? now());
    }
}
