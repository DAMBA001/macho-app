<?php

namespace App\Services\Payments\Gateways;

use App\Models\Integration;

/** Reads iOtec credentials from an integration or, failing that, the environment. */
class IotecCredentials
{
    public const REQUIRED = ['client_id', 'client_secret', 'wallet_id'];

    public const FIELDS = ['client_id', 'client_secret', 'wallet_id', 'callback_secret'];

    /** @return array<string, string>|null */
    public function for(?Integration $integration): ?array
    {
        return $this->stored($integration) ?? $this->environment();
    }

    /** @return array<string, string>|null */
    public function stored(?Integration $integration): ?array
    {
        return $this->complete($integration?->credentials ?? []);
    }

    /** @return array<string, string>|null */
    public function environment(): ?array
    {
        $values = [];

        foreach (self::FIELDS as $field) {
            $values[$field] = config('payments.iotec.'.$field);
        }

        return $this->complete($values);
    }

    public function source(?Integration $integration): ?string
    {
        return match (true) {
            $this->stored($integration) !== null => 'account',
            $this->environment() !== null => 'environment',
            default => null,
        };
    }

    private function complete(array $values): ?array
    {
        $clean = [];

        foreach (self::FIELDS as $field) {
            $value = $values[$field] ?? null;
            $clean[$field] = is_string($value) ? trim($value) : '';
        }

        foreach (self::REQUIRED as $field) {
            if ($clean[$field] === '') {
                return null;
            }
        }

        return $clean;
    }
}
