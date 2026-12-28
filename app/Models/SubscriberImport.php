<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriberImport extends Model
{
    use BelongsToAccount;

    public const PREVIEW = 'preview';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const DISCARDED = 'discarded';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'account_id',
        'user_id',
        'confirmed_by',
        'status',
        'filename',
        'disk',
        'path',
        'total_rows',
        'valid_rows',
        'skipped_rows',
        'processed_rows',
        'created_rows',
        'failed_rows',
        'accepted_rows',
        'failures',
        'error',
        'expires_at',
        'started_at',
        'finished_at',
    ];

    protected $hidden = ['disk', 'path', 'accepted_rows'];

    protected $attributes = [
        'status' => self::PREVIEW,
        'total_rows' => 0,
        'valid_rows' => 0,
        'skipped_rows' => 0,
        'processed_rows' => 0,
        'created_rows' => 0,
        'failed_rows' => 0,
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'skipped_rows' => 'integer',
            'processed_rows' => 'integer',
            'created_rows' => 'integer',
            'failed_rows' => 'integer',
            'accepted_rows' => 'array',
            'failures' => 'array',
            'expires_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isPreview(): bool
    {
        return $this->status === self::PREVIEW;
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    public function hasRun(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING, self::COMPLETED, self::FAILED], true);
    }

    public function percent(): int
    {
        if ($this->status === self::COMPLETED) {
            return 100;
        }

        return $this->valid_rows > 0 ? (int) floor($this->processed_rows * 100 / $this->valid_rows) : 0;
    }
}
