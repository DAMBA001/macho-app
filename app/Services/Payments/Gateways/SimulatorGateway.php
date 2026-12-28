<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGateway;
use App\Data\GatewayResult;
use App\Enums\PaymentStatus;
use App\Models\Integration;
use App\Models\Payment;
use App\Services\Payments\GatewayException;
use App\Services\Payments\UntrustedCallback;
use App\Support\Money;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Local stand-in for a mobile money provider. Payments settle on the next
 * status check or signed callback. Numbers ending in 0000 fail.
 */
class SimulatorGateway implements PaymentGateway
{
    public const PROVIDER = 'simulator';

    public function initiate(Integration $integration, Payment $payment): GatewayResult
    {
        $this->guard();

        return new GatewayResult(
            PaymentStatus::Pending,
            providerReference: 'sim-'.$payment->reference,
            amount: $payment->amount(),
            raw: ['simulated' => true],
        );
    }

    public function status(Integration $integration, Payment $payment): GatewayResult
    {
        $this->guard();

        $suffix = (string) config('payments.simulator.failing_suffix');
        $fails = $suffix !== '' && str_ends_with((string) $payment->payer_phone, $suffix);

        return new GatewayResult(
            status: $fails ? PaymentStatus::Failed : PaymentStatus::Confirmed,
            providerReference: $payment->provider_reference ?? 'sim-'.$payment->reference,
            receiptNumber: $fails ? null : 'SIM-'.strtoupper(substr(str_replace('-', '', $payment->reference), 0, 12)),
            amount: $payment->amount(),
            failureReason: $fails ? 'Simulated failure: the payer declined the prompt.' : null,
            raw: ['simulated' => true],
        );
    }

    public function parseCallback(Integration $integration, Request $request): array
    {
        if (app()->isProduction()) {
            throw new UntrustedCallback('The payment simulator cannot be used in production.');
        }

        $secret = $this->secret($integration);
        $body = $request->getContent();
        $signature = (string) $request->header((string) config('payments.simulator.signature_header'), '');

        if ($secret === '' || ! hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
            throw new UntrustedCallback('The simulator callback signature is invalid.');
        }

        $data = json_decode($body, true);
        $status = is_array($data) && is_string($data['status'] ?? null) ? PaymentStatus::tryFrom($data['status']) : null;

        if ($status === null || ! is_string($data['reference'] ?? null) || ! is_int($data['amount_minor'] ?? null) || ! is_string($data['currency'] ?? null)) {
            throw new UntrustedCallback('The simulator callback is malformed.');
        }

        try {
            $amount = new Money($data['amount_minor'], $data['currency']);
        } catch (InvalidArgumentException) {
            throw new UntrustedCallback('The simulator callback is malformed.');
        }

        $string = fn (string $key) => is_string($data[$key] ?? null) ? $data[$key] : null;

        return [$data['reference'], new GatewayResult(
            status: $status,
            providerReference: $string('provider_reference'),
            receiptNumber: $string('receipt_number'),
            amount: $amount,
            failureReason: $string('failure_reason'),
            raw: array_filter(['simulated' => true, 'payer' => $string('payer')]),
        )];
    }

    /** Build the signed callback the simulator would send for a payment. */
    public function callbackFor(Integration $integration, Payment $payment, ?GatewayResult $result = null): Request
    {
        $result ??= $this->status($integration, $payment);

        return $this->signedRequest($integration, [
            'reference' => $payment->reference,
            'status' => $result->status->value,
            'provider_reference' => $result->providerReference,
            'receipt_number' => $result->receiptNumber,
            'amount_minor' => ($result->amount ?? $payment->amount())->minor,
            'currency' => ($result->amount ?? $payment->amount())->currency,
            'failure_reason' => $result->failureReason,
            'payer' => $payment->payer_phone,
        ]);
    }

    public function signedRequest(Integration $integration, array $payload): Request
    {
        $this->guard();

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $header = (string) config('payments.simulator.signature_header');

        return Request::create('/api/callbacks/payments/'.$integration->callback_key, 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.strtoupper(str_replace('-', '_', $header)) => hash_hmac('sha256', $body, $this->secret($integration)),
        ], $body);
    }

    private function secret(Integration $integration): string
    {
        $secret = ($integration->credentials ?? [])['signing_secret'] ?? '';

        return is_string($secret) ? $secret : '';
    }

    private function guard(): void
    {
        if (app()->isProduction()) {
            throw new GatewayException('The payment simulator cannot be used in production.', definitive: true);
        }
    }
}
