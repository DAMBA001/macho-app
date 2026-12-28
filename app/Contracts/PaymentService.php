<?php

namespace App\Contracts;

use App\Data\GatewayResult;
use App\Data\PaymentRequest;
use App\Models\Payment;

interface PaymentService
{
    /** Create a pending payment and hand it to the account's active gateway. */
    public function initiate(PaymentRequest $request): Payment;

    /** Record money received outside a gateway and confirm it. */
    public function recordManual(PaymentRequest $request): Payment;

    /** Apply a gateway result. Safe to call repeatedly with the same result. */
    public function applyResult(Payment $payment, GatewayResult $result): Payment;

    public function refresh(Payment $payment): Payment;

    public function reverse(Payment $payment, string $reason): Payment;
}
