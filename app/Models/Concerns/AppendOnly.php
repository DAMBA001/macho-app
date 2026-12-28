<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Rows of this model are written once and never changed or removed.
 */
trait AppendOnly
{
    public function initializeAppendOnly(): void
    {
        $this->timestamps = false;
    }

    public static function bootAppendOnly(): void
    {
        static::creating(function ($model): void {
            $model->created_at ??= now();
        });
        static::updating(fn () => throw new LogicException(static::class.' records cannot be changed.'));
        static::deleting(fn () => throw new LogicException(static::class.' records cannot be deleted.'));
    }
}
