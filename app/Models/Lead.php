<?php

namespace App\Models;

use App\Enums\LeadStage;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lead extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'assigned_to',
        'package_id',
        'subscriber_id',
        'name',
        'phone',
        'email',
        'address',
        'source',
        'stage',
        'next_action',
        'next_action_at',
        'notes',
        'converted_at',
    ];

    protected $attributes = [
        'stage' => 'new',
    ];

    protected function casts(): array
    {
        return [
            'stage' => LeadStage::class,
            'next_action_at' => 'immutable_datetime',
            'converted_at' => 'immutable_datetime',
        ];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    public function isConverted(): bool
    {
        return $this->stage === LeadStage::Converted || $this->converted_at !== null || $this->subscriber_id !== null;
    }

    public function isNextActionOverdue(): bool
    {
        return ! $this->isConverted()
            && $this->stage !== LeadStage::Lost
            && $this->next_action_at !== null
            && $this->next_action_at->isPast();
    }
}
