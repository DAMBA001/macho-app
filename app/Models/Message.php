<?php

namespace App\Models;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'subscriber_id',
        'integration_id',
        'user_id',
        'channel',
        'event',
        'recipient',
        'subject',
        'body',
        'status',
        'provider_reference',
        'dedupe_key',
        'segments',
        'cost_minor',
        'error',
        'sent_at',
        'delivered_at',
    ];

    protected $attributes = [
        'status' => 'queued',
        'channel' => 'sms',
        'segments' => 1,
    ];

    protected function casts(): array
    {
        return [
            'segments' => 'integer',
            'cost_minor' => 'integer',
            'channel' => MessageChannel::class,
            'status' => MessageStatus::class,
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
        ];
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id');
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class, 'integration_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
