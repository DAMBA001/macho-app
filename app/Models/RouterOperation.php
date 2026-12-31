<?php

namespace App\Models;

use App\Enums\RouterOperationStatus;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouterOperation extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'mikrotik_device_id',
        'user_id',
        'operation',
        'status',
        'payload',
        'result',
        'error',
        'attempts',
        'started_at',
        'finished_at',
    ];

    protected $attributes = [
        'status' => 'queued',
        'attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'result' => 'array',
            'attempts' => 'integer',
            'status' => RouterOperationStatus::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class, 'mikrotik_device_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
