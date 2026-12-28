<?php

namespace App\Models;

use App\Enums\AccessDenialReason;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessAttempt extends Model
{
    use AppendOnly, BelongsToAccount;

    protected $fillable = [
        'account_id',
        'mikrotik_device_id',
        'subscriber_id',
        'username',
        'mac_address',
        'accepted',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'accepted' => 'boolean',
            'created_at' => 'immutable_datetime',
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

    public function denialReason(): ?AccessDenialReason
    {
        return $this->reason === null ? null : AccessDenialReason::tryFrom($this->reason);
    }
}
