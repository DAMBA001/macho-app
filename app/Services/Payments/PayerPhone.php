<?php

namespace App\Services\Payments;

use InvalidArgumentException;

class PayerPhone
{
    public function normalize(string $phone, ?string $countryCode): string
    {
        $compact = preg_replace('/[\s\-.()]+/', '', trim($phone)) ?? '';

        if (str_starts_with($compact, '00')) {
            $compact = '+'.substr($compact, 2);
        }

        if (str_starts_with($compact, '+')) {
            $digits = substr($compact, 1);
        } else {
            $code = config('payments.calling_codes.'.strtoupper((string) $countryCode));

            if ($code === null || ! ctype_digit($compact)) {
                throw new InvalidArgumentException('Enter the phone number in international format, starting with +.');
            }

            $digits = match (true) {
                str_starts_with($compact, '0') => $code.ltrim($compact, '0'),
                str_starts_with($compact, $code) && strlen($compact) >= strlen($code) + 8 => $compact,
                default => $code.$compact,
            };
        }

        if (! preg_match('/^[1-9]\d{7,14}$/', $digits) || (str_starts_with($digits, '256') && strlen($digits) !== 12)) {
            throw new InvalidArgumentException('Enter a valid phone number, for example +256700123456.');
        }

        return '+'.$digits;
    }
}
