<?php

namespace App\Services\Staff;

use Closure;

/**
 * Normalizes staff phone numbers to E.164.
 */
class StaffPhone
{
    public function normalize(?string $phone, ?string $countryCode = null): ?string
    {
        $phone = trim((string) $phone);

        if ($phone === '' || ! preg_match('/^\+?[0-9\s().-]+$/', $phone)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $phone);
        $country = strtoupper((string) $countryCode);
        $code = config('staff.dialing_codes.'.$country) ?? config('workspace.countries.'.$country.'.dial');

        if (str_starts_with($phone, '+')) {
            $number = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $number = substr($digits, 2);
        } elseif ($code === null) {
            return null;
        } elseif (str_starts_with($digits, '0')) {
            $number = $code.substr($digits, 1);
        } elseif (str_starts_with($digits, $code) && strlen($digits) >= strlen($code) + 8) {
            $number = $digits;
        } else {
            $number = $code.$digits;
        }

        return preg_match('/^[1-9][0-9]{7,14}$/', $number) ? '+'.$number : null;
    }

    /** @return list<mixed> */
    public function rules(?string $countryCode): array
    {
        return ['bail', 'nullable', 'string', 'max:32', function (string $attribute, mixed $value, Closure $fail) use ($countryCode): void {
            if ($this->normalize($value, $countryCode) === null) {
                $fail('Enter a valid phone number, such as +256700123456.');
            }
        }];
    }
}
