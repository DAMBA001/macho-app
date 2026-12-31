<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'subscriber_id',
        'package_id',
        'number',
        'status',
        'currency',
        'subtotal_minor',
        'tax_rate_bps',
        'tax_minor',
        'total_minor',
        'paid_minor',
        'renews_service',
        'issued_at',
        'due_at',
        'period_start',
        'period_end',
        'paid_at',
        'cancelled_at',
        'notes',
    ];

    protected $attributes = [
        'status' => 'pending',
        'subtotal_minor' => 0,
        'tax_rate_bps' => 0,
        'tax_minor' => 0,
        'total_minor' => 0,
        'paid_minor' => 0,
        'renews_service' => false,
    ];

    protected function casts(): array
    {
        return [
            'subtotal_minor' => 'integer',
            'tax_rate_bps' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'paid_minor' => 'integer',
            'status' => InvoiceStatus::class,
            'renews_service' => 'boolean',
            'issued_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** Includes deleted subscribers, whose invoices stay on record. */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'invoice_id');
    }

    public function total(): Money
    {
        return new Money($this->total_minor, $this->currency);
    }

    public function balance(): Money
    {
        return new Money(max(0, $this->total_minor - $this->paid_minor), $this->currency);
    }

    public function subtotal(): Money
    {
        return new Money($this->subtotal_minor, $this->currency);
    }

    public function tax(): Money
    {
        return new Money($this->tax_minor, $this->currency);
    }

    public function paid(): Money
    {
        return new Money($this->paid_minor, $this->currency);
    }

    public function overpaid(): Money
    {
        return new Money(max(0, $this->paid_minor - $this->total_minor), $this->currency);
    }

    /** @return list<string> */
    public static function openStatuses(): array
    {
        return [InvoiceStatus::Pending->value, InvoiceStatus::Partial->value, InvoiceStatus::Overdue->value];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::openStatuses());
    }

    public function isOpen(): bool
    {
        return in_array($this->status->value, self::openStatuses(), true);
    }

    public function isPastDue(): bool
    {
        return $this->due_at !== null && $this->due_at->lessThan(now());
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, [InvoiceStatus::Pending, InvoiceStatus::Overdue], true) && $this->paid_minor === 0;
    }
}
