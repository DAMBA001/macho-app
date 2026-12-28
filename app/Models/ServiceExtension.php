<?php

namespace App\Models;

use App\Enums\ServiceExtensionReason;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ServiceExtension extends Model
{
    use AppendOnly, BelongsToAccount;

    protected $fillable = [
        'account_id',
        'subscriber_id',
        'package_id',
        'user_id',
        'reason',
        'source_type',
        'source_id',
        'previous_expires_at',
        'new_expires_at',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'reason' => ServiceExtensionReason::class,
            'previous_expires_at' => 'immutable_datetime',
            'new_expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function assignedPackage(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
