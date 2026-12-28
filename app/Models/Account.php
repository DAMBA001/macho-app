<?php

namespace App\Models;

use App\Services\Workspace\WorkspaceSlug;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class Account extends Model
{
    /**
     * The fields that can be mass-assigned.
     * These are the only columns that can be set via create() or fill().
     */
    protected $fillable = [
        'company_name',
        'owner_user_id',
        'country',
        'city',
        'phone',
        'email',
        'status',
        'slug',
        'country_code',
        'timezone',
        'currency',
        'brand_name',
        'logo_path',
        'brand_color',
        'support_phone',
        'support_email',
        'terms',
        'settings',
    ];

    protected $attributes = [
        'country_code' => 'UG',
        'timezone' => 'Africa/Kampala',
        'currency' => 'UGX',
    ];

    protected $casts = [
        'settings' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (Account $account): void {
            if (blank($account->slug)) {
                $account->slug = app(WorkspaceSlug::class)->generate((string) $account->company_name);
            }
        });
    }

    // ── RELATIONSHIPS ──────────────────────────────────────────

    /**
     * The owner of this account (the user who created it).
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * All users who belong to this account (staff).
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * All physical sites belonging to this account.
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /**
     * All subscriptions (history of billing).
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * The current active subscription (or most recent).
     * Use this for plan limit checks.
     */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['active', 'trial'])
            ->latestOfMany();
    }

    /**
     * All MikroTik gateway devices belonging to this account.
     */
    public function mikrotikDevices(): HasMany
    {
        return $this->hasMany(MikrotikDevice::class);
    }

    public function deviceObservations(): HasMany
    {
        return $this->hasMany(DeviceObservation::class);
    }

    public function mikrotikPushSnapshots(): HasMany
    {
        return $this->hasMany(MikrotikPushSnapshot::class);
    }

    public function mikrotikPullMonitoringRuns(): HasMany
    {
        return $this->hasMany(MikrotikPullMonitoringRun::class);
    }

    public function networkFaultEvents(): HasMany
    {
        return $this->hasMany(NetworkFaultEvent::class);
    }

    public function faultNotificationRules(): HasMany
    {
        return $this->hasMany(FaultNotificationRule::class);
    }

    public function faultAlertDeliveries(): HasMany
    {
        return $this->hasMany(FaultAlertDelivery::class);
    }

    public function pushMonitoringFieldTrials(): HasMany
    {
        return $this->hasMany(PushMonitoringFieldTrial::class);
    }

    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class);
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(Integration::class);
    }

    // ── HELPER METHODS ─────────────────────────────────────────

    public function displayName(): string
    {
        return filled($this->brand_name) ? $this->brand_name : (string) $this->company_name;
    }

    /**
     * The brand colour when it is a safe #rrggbb value.
     */
    public function brandColor(): ?string
    {
        return is_string($this->brand_color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $this->brand_color)
            ? strtolower($this->brand_color)
            : null;
    }

    public function logoUrl(): ?string
    {
        if (blank($this->logo_path)) {
            return null;
        }

        $disk = (string) config('workspace.logo.disk', 'public');

        if ($disk === 'public') {
            return '/storage/'.ltrim($this->logo_path, '/');
        }

        return Storage::disk($disk)->url($this->logo_path);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    /**
     * Check if this account is on an active or trial subscription.
     */
    public function isActive(): bool
    {
        return $this->activeSubscription()->exists();
    }

    /**
     * Check if the account is on a trial.
     */
    public function isOnTrial(): bool
    {
        return $this->subscriptions()->where('status', 'trial')->exists();
    }
}
