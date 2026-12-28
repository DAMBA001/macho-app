<?php

namespace App\Models;

use App\Enums\VoucherStatus;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Voucher extends Model
{
    use BelongsToAccount;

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

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id');
    }
}
