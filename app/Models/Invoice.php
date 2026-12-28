<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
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

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id');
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
}
