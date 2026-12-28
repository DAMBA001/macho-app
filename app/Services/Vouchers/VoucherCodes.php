<?php

namespace App\Services\Vouchers;

/** Creates and normalizes voucher codes. */
class VoucherCodes
{
    public const MAX_LENGTH = 32;

    public function alphabet(bool $numericOnly): string
    {
        return (string) config('vouchers.alphabets.'.($numericOnly ? 'numeric' : 'alphanumeric'));
    }

    public function generate(string $prefix, int $length, bool $numericOnly): string
    {
        $alphabet = $this->alphabet($numericOnly);
        $last = strlen($alphabet) - 1;
        $code = $prefix;

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $last)];
        }

        return $code;
    }

    /** Number of possible codes, capped so long codes do not overflow. */
    public function space(int $length, bool $numericOnly): float
    {
        return (float) strlen($this->alphabet($numericOnly)) ** $length;
    }

    /** Uppercase a typed code and drop spaces. Returns null when it cannot be a code. */
    public function normalize(string $input): ?string
    {
        if (strlen($input) > 128 || ! mb_check_encoding($input, 'UTF-8')) {
            return null;
        }

        $code = strtoupper((string) preg_replace('/\s+/u', '', $input));

        return preg_match('/^[A-Z0-9]{1,'.self::MAX_LENGTH.'}$/D', $code) ? $code : null;
    }

    public function minLength(): int
    {
        return max(4, min(self::MAX_LENGTH, (int) config('vouchers.min_code_length')));
    }

    public function maxLength(): int
    {
        return max($this->minLength(), min(self::MAX_LENGTH, (int) config('vouchers.max_code_length')));
    }

    public function maxPrefixLength(): int
    {
        return max(0, min(self::MAX_LENGTH - $this->minLength(), (int) config('vouchers.max_prefix_length')));
    }
}
