<?php

namespace App\Models;

use App\Enums\VoucherStatus;
use App\Models\Concerns\BelongsToAccount;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Voucher extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'voucher_batch_id',
        'package_id',
        'subscriber_id',
        'code',
        'status',
        'expires_at',
        'redeemed_at',
        'redeemed_mac',
    ];

    protected $hidden = [
        'code',
    ];

    protected $attributes = [
        'status' => 'unused',
    ];

    protected function casts(): array
    {
        return [
            'status' => VoucherStatus::class,
            'expires_at' => 'immutable_datetime',
            'redeemed_at' => 'immutable_datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VoucherBatch::class, 'voucher_batch_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id')->withTrashed();
    }

    /** Includes deleted subscribers, whose redemption history remains. */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    /** The status, counting a voucher past its expiry as expired before the scheduler marks it. */
    public function effectiveStatus(?CarbonInterface $at = null): VoucherStatus
    {
        if ($this->status === VoucherStatus::Unused && $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at ?? now())) {
            return VoucherStatus::Expired;
        }

        return $this->status;
    }

    public function isUsable(?CarbonInterface $at = null): bool
    {
        return $this->effectiveStatus($at) === VoucherStatus::Unused;
    }

    /** A placeholder that reveals none of the code. */
    public function maskedCode(): string
    {
        return str_repeat('•', 8);
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), VoucherStatus::Unused->value)
            ->where(fn (Builder $query) => $query
                ->whereNull($this->qualifyColumn('expires_at'))
                ->orWhere($this->qualifyColumn('expires_at'), '>', now()));
    }

    public function scopeWithStatus(Builder $query, VoucherStatus $status): Builder
    {
        return match ($status) {
            VoucherStatus::Unused => $query->usable(),
            VoucherStatus::Expired => $query->where(fn (Builder $query) => $query
                ->where($this->qualifyColumn('status'), VoucherStatus::Expired->value)
                ->orWhere(fn (Builder $query) => $query
                    ->where($this->qualifyColumn('status'), VoucherStatus::Unused->value)
                    ->where($this->qualifyColumn('expires_at'), '<=', now()))),
            default => $query->where($this->qualifyColumn('status'), $status->value),
        };
    }
}
