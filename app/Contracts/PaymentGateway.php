<?php

namespace App\Contracts;

use App\Data\GatewayResult;
use App\Models\Integration;
use App\Models\Payment;
use Illuminate\Http\Request;

interface PaymentGateway
{
    /** Start collecting a payment. The result is normally pending. */
    public function initiate(Integration $integration, Payment $payment): GatewayResult;

    /** Ask the provider for the current state of a payment. */
    public function status(Integration $integration, Payment $payment): GatewayResult;

    /**
     * Verify a provider callback and return [payment reference, result].
     * Throw when the callback cannot be trusted.
     *
     * @return array{0: string, 1: GatewayResult}
     */
    public function parseCallback(Integration $integration, Request $request): array;
}
