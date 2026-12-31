<?php

namespace App\Contracts;

use App\Data\InvoiceLine;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use Carbon\CarbonInterface;

interface InvoiceService
{
    /** @param  list<InvoiceLine>  $lines */
    public function create(Subscriber $subscriber, array $lines, CarbonInterface $dueAt, ?string $notes = null): Invoice;

    /** Create the next renewal invoice, or return the open one if it exists. */
    public function createRenewal(Subscriber $subscriber): Invoice;

    public function applyPayment(Invoice $invoice, Payment $payment): Invoice;

    public function cancel(Invoice $invoice): Invoice;
}
