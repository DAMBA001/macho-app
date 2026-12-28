<?php

namespace App\Models;

use App\Enums\VoucherStatus;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoucherBatch extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'package_id',
        'created_by',
        'name',
        'quantity',
        'unit_price_minor',
        'currency',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price_minor' => 'integer',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'voucher_batch_id');
    }

    public function unitPrice(): Money
    {
        return new Money($this->unit_price_minor, $this->currency);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(now());
    }

    /** Adds vouchers_count, unused_count, redeemed_count and expired_count. */
    public function scopeWithVoucherCounts(Builder $query): Builder
    {
        return $query->withCount([
            'vouchers',
            'vouchers as unused_count' => fn (Builder $vouchers) => $vouchers->withStatus(VoucherStatus::Unused),
            'vouchers as redeemed_count' => fn (Builder $vouchers) => $vouchers->withStatus(VoucherStatus::Redeemed),
            'vouchers as expired_count' => fn (Builder $vouchers) => $vouchers->withStatus(VoucherStatus::Expired),
        ]);
    }
}
