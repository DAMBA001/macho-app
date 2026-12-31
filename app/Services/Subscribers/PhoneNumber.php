<?php

namespace App\Services\Subscribers;

use InvalidArgumentException;

class PhoneNumber
{
    /** Countries whose national numbers keep a leading zero after the calling code. */
    private const KEEP_LEADING_ZERO = ['IT', 'CI', 'CG', 'GA'];

    public function toE164(string $phone, ?string $countryCode): string
    {
        $compact = preg_replace('/[\s\-.()\/]+/u', '', trim($phone)) ?? '';

        if (str_starts_with($compact, '00')) {
            $compact = '+'.substr($compact, 2);
        }

        $digits = str_starts_with($compact, '+')
            ? substr($compact, 1)
            : $this->fromNational($compact, strtoupper((string) $countryCode));

        if (! preg_match('/^[1-9]\d{7,14}$/', $digits) || ! $this->hasValidLength($digits)) {
            throw new InvalidArgumentException('Enter a valid phone number, for example +256700123456.');
        }

        return '+'.$digits;
    }

    private function fromNational(string $number, string $country): string
    {
        $code = config('subscribers.calling_codes.'.$country);

        if ($code === null || ! ctype_digit($number)) {
            throw new InvalidArgumentException('Enter the phone number in international format, starting with +.');
        }

        if (str_starts_with($number, '0') && ! in_array($country, self::KEEP_LEADING_ZERO, true)) {
            return $code.ltrim($number, '0');
        }

        if (str_starts_with($number, $code)) {
            $known = config('subscribers.national_lengths.'.$code) !== null;
            $includesCode = $known
                ? ! $this->isNationalLength($code, strlen($number))
                : strlen($number) >= strlen($code) + 8;

            if ($includesCode) {
                return $number;
            }
        }

        return $code.$number;
    }

    private function hasValidLength(string $digits): bool
    {
        foreach (array_unique(config('subscribers.calling_codes')) as $code) {
            if (str_starts_with($digits, (string) $code)) {
                return $this->isNationalLength((string) $code, strlen($digits) - strlen((string) $code));
            }
        }

        return true;
    }

    private function isNationalLength(string $code, int $length): bool
    {
        $allowed = config('subscribers.national_lengths.'.$code);

        return $allowed === null ? $length >= 6 && $length <= 12 : in_array($length, $allowed, true);
    }
}
