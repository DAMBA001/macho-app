<?php

namespace App\Services\Messaging;

use App\Models\Account;

class SmsRecipient
{
    /** Normalize a phone number to E.164, or return null when it is not usable. */
    public function normalize(?string $phone, Account $account): ?string
    {
        $value = (string) preg_replace('/[\s().\-\/]+/', '', trim((string) $phone));

        if ($value === '') {
            return null;
        }

        if (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }

        if (! str_starts_with($value, '+')) {
            $country = strtoupper((string) $account->country_code);
            $dial = config("workspace.countries.{$country}.dial");

            if ($dial === null || ! ctype_digit($value)) {
                return null;
            }

            $dial = (string) $dial;

            if (str_starts_with($value, '0') && ! in_array($country, ['IT', 'CI', 'CG', 'GA'], true)) {
                $value = '+'.$dial.ltrim($value, '0');
            } elseif (str_starts_with($value, $dial) && strlen($value) >= strlen($dial) + 8) {
                $value = '+'.$value;
            } else {
                $value = '+'.$dial.$value;
            }
        }

        return preg_match('/^\+[1-9]\d{7,14}$/D', $value) ? $value : null;
    }
}
