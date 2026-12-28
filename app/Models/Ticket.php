<?php

namespace App\Models;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'subscriber_id',
        'assigned_to',
        'number',
        'subject',
        'description',
        'status',
        'priority',
        'category',
        'source',
        'due_at',
        'resolved_at',
        'resolution',
    ];

    protected $attributes = [
        'status' => 'open',
        'priority' => 'normal',
        'source' => 'console',
    ];

    protected function casts(): array
    {
        return [
            'status' => TicketStatus::class,
            'priority' => TicketPriority::class,
            'due_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TicketComment::class, 'ticket_id');
    }

    /** Comments the subscriber may see. */
    public function publicComments(): HasMany
    {
        return $this->comments()->where('is_internal', false);
    }

    /** @return list<string> */
    public static function activeStatuses(): array
    {
        return [TicketStatus::Open->value, TicketStatus::InProgress->value, TicketStatus::Waiting->value];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::activeStatuses());
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->active()->whereNotNull('due_at')->where('due_at', '<', now()->utc());
    }

    public function isActive(): bool
    {
        return in_array($this->status->value, self::activeStatuses(), true);
    }

    public function isOverdue(): bool
    {
        return $this->isActive() && $this->due_at !== null && $this->due_at->isPast();
    }
}
