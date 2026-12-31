<?php

namespace App\Listeners\Invoicing;

use App\Events\PaymentReversed;
use App\Services\Invoicing\InvoiceManager;
use App\Tenancy\TenantContext;

class ReverseInvoicePayment
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly InvoiceManager $invoices,
    ) {}

    /** Named so Laravel's listener discovery does not register it a second time. */
    public function reverse(PaymentReversed $event): void
    {
        $payment = $event->payment;

        if ($payment->invoice_id === null) {
            return;
        }

        $this->tenant->runAs((int) $payment->account_id, fn () => $this->invoices->reversePayment($payment));
    }
}
