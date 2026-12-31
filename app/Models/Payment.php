<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Payment extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'subscriber_id',
        'package_id',
        'invoice_id',
        'integration_id',
        'mikrotik_device_id',
        'recorded_by',
        'reference',
        'provider',
        'provider_reference',
        'receipt_number',
        'method',
        'purpose',
        'channel',
        'status',
        'amount_minor',
        'currency',
        'payer_phone',
        'payer_reference',
        'renews_service',
        'checkout_url',
        'metadata',
        'failure_reason',
        'confirmed_at',
        'applied_at',
        'reversed_at',
        'last_checked_at',
    ];

    protected $attributes = [
        'status' => 'pending',
        'purpose' => 'renewal',
        'channel' => 'console',
        'renews_service' => true,
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'metadata' => 'array',
            'method' => PaymentMethod::class,
            'purpose' => PaymentPurpose::class,
            'status' => PaymentStatus::class,
            'renews_service' => 'boolean',
            'confirmed_at' => 'immutable_datetime',
            'applied_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'last_checked_at' => 'immutable_datetime',
        ];
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class, 'integration_id');
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class, 'mikrotik_device_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class, 'payment_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'payment_id');
    }

    protected static function booted(): void
    {
        static::creating(function (Payment $payment): void {
            $payment->reference ??= (string) Str::uuid();
        });
    }

    public function amount(): Money
    {
        return new Money($this->amount_minor, $this->currency);
    }

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    public function isManual(): bool
    {
        return $this->provider === 'manual';
    }

    public function isSimulated(): bool
    {
        return $this->provider === 'simulator';
    }

    public function isInvoicePayment(): bool
    {
        return $this->purpose === PaymentPurpose::Invoice || $this->invoice_id !== null;
    }
}
