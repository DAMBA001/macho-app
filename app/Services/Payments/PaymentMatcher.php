<?php

namespace App\Services\Payments;

use App\Models\Integration;
use App\Models\Payment;
use App\Models\Subscriber;
use Illuminate\Support\Str;

/** Finds payments by reference and subscribers by account number. */
class PaymentMatcher
{
    public function payment(Integration $integration, string $reference, ?string $providerReference = null): ?Payment
    {
        $query = fn () => Payment::query()
            ->where('account_id', $integration->account_id)
            ->where('integration_id', $integration->id)
            ->where('provider', $integration->provider);

        if (Str::isUuid($reference) && ($payment = $query()->where('reference', strtolower($reference))->first())) {
            return $payment;
        }

        foreach (array_unique(array_filter([$providerReference, $reference])) as $candidate) {
            if (strlen($candidate) <= 128 && ($payment = $query()->where('provider_reference', $candidate)->first())) {
                return $payment;
            }
        }

        return null;
    }

    public function subscriber(int $accountId, ?string $accountNumber): ?Subscriber
    {
        $accountNumber = trim((string) $accountNumber);

        if ($accountNumber === '' || mb_strlen($accountNumber) > 32) {
            return null;
        }

        $matches = Subscriber::query()
            ->where('account_id', $accountId)
            ->whereRaw('LOWER(account_number) = ?', [Str::lower($accountNumber)])
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
