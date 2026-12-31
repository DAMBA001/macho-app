<?php

namespace App\Models;

use App\Enums\LedgerEntryType;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerEntry extends Model
{
    use AppendOnly, BelongsToAccount;

    protected $fillable = [
        'account_id',
        'payment_id',
        'subscriber_id',
        'invoice_id',
        'reverses_entry_id',
        'user_id',
        'type',
        'amount_minor',
        'currency',
        'idempotency_key',
        'description',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'type' => LedgerEntryType::class,
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'reverses_entry_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function amount(): Money
    {
        return new Money($this->amount_minor, $this->currency);
    }
}
