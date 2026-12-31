<?php

namespace App\Models;

use App\Enums\MessageChannel;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class MessageTemplate extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'event',
        'channel',
        'is_enabled',
        'subject',
        'body',
    ];

    protected $attributes = [
        'channel' => 'sms',
        'is_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'channel' => MessageChannel::class,
            'is_enabled' => 'boolean',
        ];
    }
}
