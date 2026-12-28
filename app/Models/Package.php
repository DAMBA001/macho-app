<?php

namespace App\Models;

use App\Enums\DurationUnit;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Enums\SubscriberType;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Package extends Model
{
    use BelongsToAccount, HasFactory, SoftDeletes;

    protected $fillable = [
        'account_id',
        'name',
        'description',
        'type',
        'status',
        'price_minor',
        'currency',
        'duration_value',
        'duration_unit',
        'download_kbps',
        'upload_kbps',
        'burst_download_kbps',
        'burst_upload_kbps',
        'burst_threshold_download_kbps',
        'burst_threshold_upload_kbps',
        'burst_seconds',
        'data_cap_bytes',
        'device_limit',
        'grace_minutes',
        'fup_limit_bytes',
        'fup_action',
        'fup_period',
        'fup_download_kbps',
        'fup_upload_kbps',
        'sort_order',
    ];

    protected $attributes = [
        'status' => 'live',
        'device_limit' => 1,
        'grace_minutes' => 0,
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'duration_value' => 'integer',
            'download_kbps' => 'integer',
            'upload_kbps' => 'integer',
            'burst_download_kbps' => 'integer',
            'burst_upload_kbps' => 'integer',
            'burst_threshold_download_kbps' => 'integer',
            'burst_threshold_upload_kbps' => 'integer',
            'burst_seconds' => 'integer',
            'data_cap_bytes' => 'integer',
            'device_limit' => 'integer',
            'grace_minutes' => 'integer',
            'fup_limit_bytes' => 'integer',
            'fup_download_kbps' => 'integer',
            'fup_upload_kbps' => 'integer',
            'sort_order' => 'integer',
            'type' => PackageType::class,
            'status' => PackageStatus::class,
            'duration_unit' => DurationUnit::class,
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'package_id');
    }

    /** Routers this package is limited to. An empty list means every router. */
    public function routers(): BelongsToMany
    {
        return $this->belongsToMany(MikrotikDevice::class, 'package_routers');
    }

    public function price(): Money
    {
        return new Money($this->price_minor, $this->currency);
    }

    public function expiryFrom(CarbonInterface $from): CarbonImmutable
    {
        return $this->duration_unit->addTo($from, $this->duration_value);
    }

    public function supports(SubscriberType $type): bool
    {
        return $this->type->supports($type);
    }

    public function isAvailableOn(MikrotikDevice $router): bool
    {
        $ids = $this->routers()->pluck('mikrotik_devices.id');

        return $ids->isEmpty() || $ids->contains($router->getKey());
    }
}
