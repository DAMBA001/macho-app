<?php

namespace App\Models;

use App\Enums\AuditSource;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AuditLog extends Model
{
    use AppendOnly, BelongsToAccount;

    protected $fillable = [
        'account_id',
        'user_id',
        'source',
        'action',
        'subject_type',
        'subject_id',
        'old_values',
        'new_values',
        'context',
        'ip_address',
        'user_agent',
    ];

    protected $attributes = [
        'source' => 'user',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'context' => 'array',
            'source' => AuditSource::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
