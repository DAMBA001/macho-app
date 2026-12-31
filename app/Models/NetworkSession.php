<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NetworkSession extends Model
{
    use BelongsToAccount;

    public const STALE = 'Stale-Session';

    public const REPLACED = 'Replaced-Session';

    public const DISCONNECTED = 'Admin-Reset';

    public $timestamps = false;

    protected $fillable = [
        'account_id',
        'mikrotik_device_id',
        'subscriber_id',
        'session_key',
        'acct_session_id',
        'username',
        'service_type',
        'framed_ip',
        'mac_address',
        'started_at',
        'last_update_at',
        'stopped_at',
        'upload_bytes',
        'download_bytes',
        'terminate_cause',
    ];

    protected $attributes = [
        'upload_bytes' => 0,
        'download_bytes' => 0,
    ];

    protected function casts(): array
    {
        return [
            'upload_bytes' => 'integer',
            'download_bytes' => 'integer',
            'started_at' => 'immutable_datetime',
            'last_update_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class, 'mikrotik_device_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id');
    }

    public function scopeOnline(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    public function isOnline(): bool
    {
        return $this->stopped_at === null;
    }

    public function totalBytes(): int
    {
        return $this->upload_bytes + $this->download_bytes;
    }
}
