<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FaultNotificationRule extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'name',
        'enabled',
        'min_severity',
        'scopes_json',
        'channels_json',
        'cooldown_minutes',
        'notify_resolved',
        'recipients_json',
        'last_triggered_at',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'scopes_json' => 'array',
        'channels_json' => 'array',
        'notify_resolved' => 'boolean',
        'recipients_json' => 'array',
        'last_triggered_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(FaultAlertDelivery::class);
    }
}
