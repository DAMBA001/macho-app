<?php

namespace App\Contracts;

use App\Data\VoucherBatchRequest;
use App\Models\MikrotikDevice;
use App\Models\Subscriber;
use App\Models\VoucherBatch;

interface VoucherService
{
    public function generate(VoucherBatchRequest $request): VoucherBatch;

    /** Redeem a code once and return the subscriber who received service. */
    public function redeem(string $code, ?Subscriber $subscriber = null, ?MikrotikDevice $router = null, ?string $macAddress = null): Subscriber;
}
