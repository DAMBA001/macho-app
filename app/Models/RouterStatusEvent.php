<?php

namespace App\Models;

use App\Enums\RouterConnectionStatus;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouterStatusEvent extends Model
{
    use BelongsToAccount;

    public const ALERT_NONE = 'none';

    public const ALERT_QUEUED = 'queued';

    public const ALERT_SENT = 'sent';

    public const ALERT_SUPPRESSED = 'suppressed';

    protected $fillable = [
        'account_id',
        'mikrotik_device_id',
        'status',
        'setup_key',
        'reason',
        'alert_status',
        'alerted_at',
        'alert_result',
        'occurred_at',
    ];

    protected $attributes = [
        'alert_status' => self::ALERT_NONE,
    ];

    protected function casts(): array
    {
        return [
            'status' => RouterConnectionStatus::class,
            'alert_result' => 'array',
            'alerted_at' => 'immutable_datetime',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class, 'mikrotik_device_id');
    }
}
