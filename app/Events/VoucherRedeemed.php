<?php

namespace App\Events;

use App\Models\Subscriber;
use App\Models\Voucher;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class VoucherRedeemed implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Voucher $voucher,
        public Subscriber $subscriber,
    ) {}
}
