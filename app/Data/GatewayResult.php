<?php

namespace App\Data;

use App\Enums\PaymentStatus;
use App\Support\Money;

final readonly class GatewayResult
{
    public function __construct(
        public PaymentStatus $status,
        public ?string $providerReference = null,
        public ?string $receiptNumber = null,
        public ?Money $amount = null,
        public ?string $checkoutUrl = null,
        public ?string $failureReason = null,
        public array $raw = [],
    ) {}
}
