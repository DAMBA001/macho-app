<?php

namespace App\Services\Hotspot;

use InvalidArgumentException;

/** Turns the phone number a customer types into E.164. */
class HotspotPhone
{
    private const KEEP_LEADING_ZERO = ['IT', 'CI', 'CG', 'GA'];

    public function normalize(string $phone, ?string $countryCode): string
    {
        $compact = preg_replace('/[\s\-.()\/]+/u', '', trim($phone)) ?? '';

        if (str_starts_with($compact, '00')) {
            $compact = '+'.substr($compact, 2);
        }

        if (str_starts_with($compact, '+')) {
            $digits = substr($compact, 1);
        } else {
            $country = strtoupper((string) $countryCode);
            $code = config('subscribers.calling_codes.'.$country) ?? config('payments.calling_codes.'.$country);

            if ($code === null || ! ctype_digit($compact)) {
                throw new InvalidArgumentException('Enter the phone number in international format, starting with +.');
            }

            $code = (string) $code;
            $lengths = config('subscribers.national_lengths.'.$code);

            if (str_starts_with($compact, '0') && ! in_array($country, self::KEEP_LEADING_ZERO, true)) {
                $digits = $code.ltrim($compact, '0');
            } elseif (str_starts_with($compact, $code) && ($lengths !== null
                ? ! in_array(strlen($compact), $lengths, true)
                : strlen($compact) >= strlen($code) + 8)) {
                $digits = $compact;
            } else {
                $digits = $code.$compact;
            }
        }

        if (! preg_match('/^[1-9]\d{7,14}$/', $digits) || ! $this->hasValidLength($digits)) {
            throw new InvalidArgumentException('Enter a valid phone number, for example +256700123456.');
        }

        return '+'.$digits;
    }

    public function tryNormalize(mixed $phone, ?string $countryCode): ?string
    {
        if (! is_string($phone) || trim($phone) === '' || strlen($phone) > 40) {
            return null;
        }

        try {
            return $this->normalize($phone, $countryCode);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function hasValidLength(string $digits): bool
    {
        foreach ((array) config('subscribers.national_lengths', []) as $code => $lengths) {
            $code = (string) $code;

            if (str_starts_with($digits, $code)) {
                return in_array(strlen($digits) - strlen($code), $lengths, true);
            }
        }

        return true;
    }
}
