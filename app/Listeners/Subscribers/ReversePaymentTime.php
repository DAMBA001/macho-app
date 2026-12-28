<?php

namespace App\Listeners\Subscribers;

use App\Events\PaymentReversed;
use App\Services\Subscribers\SubscriberManager;
use App\Tenancy\TenantContext;

class ReversePaymentTime
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SubscriberManager $subscribers,
    ) {}

    /** Named so Laravel's listener discovery does not register it a second time. */
    public function reverse(PaymentReversed $event): void
    {
        $payment = $event->payment;

        $this->tenant->runAs((int) $payment->account_id, fn () => $this->subscribers->reversePayment($payment));
    }
}
