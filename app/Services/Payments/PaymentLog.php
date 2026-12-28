<?php

namespace App\Services\Payments;

use App\Data\GatewayResult;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Illuminate\Support\Str;

/** Appends steps to a payment's event history. */
class PaymentLog
{
    public function record(Payment $payment, string $type, array $payload = []): PaymentEvent
    {
        $payload = array_filter($payload, fn ($value) => $value !== null && $value !== []);

        return PaymentEvent::query()->create([
            'account_id' => $payment->account_id,
            'payment_id' => $payment->id,
            'type' => $type,
            'payload' => $payload === [] ? null : $payload,
        ]);
    }

    public function describe(GatewayResult $result): array
    {
        return [
            'status' => $result->status->value,
            'provider_reference' => $result->providerReference,
            'amount' => $result->amount?->jsonSerialize(),
            'reason' => $result->failureReason === null ? null : Str::limit($result->failureReason, 250),
            'provider' => $this->sanitize($result->raw),
        ];
    }

    /** Keep only short scalar provider fields. */
    public function sanitize(array $raw): array
    {
        $clean = [];

        foreach (array_slice($raw, 0, 20, true) as $key => $value) {
            if (preg_match('/secret|token|password|credential|authorization|key/i', (string) $key)) {
                continue;
            }

            if (is_scalar($value)) {
                $clean[Str::limit((string) $key, 40, '')] = is_string($value) ? Str::limit($value, 200) : $value;
            }
        }

        return $clean;
    }
}
