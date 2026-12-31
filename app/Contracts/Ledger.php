<?php

namespace App\Contracts;

use App\Models\LedgerEntry;
use App\Models\Payment;

interface Ledger
{
    /** Post a confirmed payment once. */
    public function postPayment(Payment $payment): LedgerEntry;

    /** Post the opposite of an entry once. */
    public function reverse(LedgerEntry $entry, string $reason): LedgerEntry;
}
