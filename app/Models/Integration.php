<?php

namespace App\Models;

use App\Enums\IntegrationKind;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Integration extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'kind',
        'provider',
        'environment',
        'is_active',
        'credentials',
        'settings',
        'callback_key',
        'last_verified_at',
    ];

    protected $hidden = [
        'credentials',
        'callback_key',
    ];

    protected $attributes = [
        'environment' => 'sandbox',
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'kind' => IntegrationKind::class,
            'is_active' => 'boolean',
            'credentials' => 'encrypted:array',
            'last_verified_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Integration $integration): void {
            $integration->callback_key ??= (string) Str::uuid();
        });
    }
}
