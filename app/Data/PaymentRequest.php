<?php

namespace App\Data;

use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Models\Invoice;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Support\Money;

final readonly class PaymentRequest
{
    public function __construct(
        public Money $amount,
        public PaymentMethod $method,
        public PaymentPurpose $purpose = PaymentPurpose::Renewal,
        public ?Subscriber $subscriber = null,
        public ?Package $package = null,
        public ?Invoice $invoice = null,
        public ?MikrotikDevice $router = null,
        public ?string $payerPhone = null,
        public string $channel = 'console',
        public bool $renewsService = true,
        public ?string $receiptNumber = null,
        public array $metadata = [],
    ) {}
}
