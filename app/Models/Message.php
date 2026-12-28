<?php

namespace App\Models;

use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Enums\Permission;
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

    /** Includes deleted subscribers, whose message history remains. */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    public function isSimulated(): bool
    {
        return $this->integration?->provider === 'simulator';
    }

    public function eventLabel(): string
    {
        return match ($this->event) {
            null => 'Message',
            'manual' => str_starts_with((string) $this->dedupe_key, 'test:') ? 'Test' : 'Manual',
            default => config('messaging.templates.'.$this->event.'.label') ?? ucfirst(str_replace('_', ' ', $this->event)),
        };
    }

    /** Why the body is withheld from this viewer, or null when it can be shown. */
    public function hiddenReason(User $viewer): ?string
    {
        return match ($this->event) {
            MessageEvent::Credentials->value => $viewer->can(Permission::SubscribersViewCredentials->value) ? null : 'credentials',
            MessageEvent::VoucherIssued->value => $viewer->can(Permission::VouchersManage->value) ? null : 'voucher',
            default => null,
        };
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
