<?php

namespace App\Support;

use InvalidArgumentException;
use JsonSerializable;

/**
 * An amount held as an integer number of minor units of one currency.
 */
final readonly class Money implements JsonSerializable
{
    public string $currency;

    public function __construct(public int $minor, string $currency)
    {
        $currency = strtoupper($currency);

        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException("Invalid currency code [{$currency}].");
        }

        $this->currency = $currency;
    }

    public static function zero(string $currency): self
    {
        return new self(0, $currency);
    }

    /**
     * Parse a decimal string such as "1500" or "12.50" without using floats.
     */
    public static function fromDecimal(string|int $amount, string $currency): self
    {
        $currency = strtoupper($currency);
        $exponent = self::exponentFor($currency);
        $value = trim((string) $amount);

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $parts)) {
            throw new InvalidArgumentException("Invalid amount [{$value}].");
        }

        $fraction = $parts[3] ?? '';

        if (strlen(rtrim($fraction, '0')) > $exponent) {
            throw new InvalidArgumentException("{$currency} supports {$exponent} decimal places.");
        }

        $fraction = str_pad(substr($fraction, 0, $exponent), $exponent, '0');
        $digits = ltrim($parts[2].$fraction, '0') ?: '0';

        if (strlen($digits) > 18) {
            throw new InvalidArgumentException('Amount is too large.');
        }

        $minor = (int) $digits;

        return new self($parts[1] === '-' ? -$minor : $minor, $currency);
    }

    public static function exponentFor(string $currency): int
    {
        return (int) config('billing.currency_exponents.'.strtoupper($currency), 2);
    }

    public function exponent(): int
    {
        return self::exponentFor($this->currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function multiply(int $factor): self
    {
        return new self($this->minor * $factor, $this->currency);
    }

    /**
     * Apply a rate in basis points (1800 = 18%), rounding half away from zero.
     */
    public function percentage(int $basisPoints): self
    {
        $product = $this->minor * $basisPoints;
        $rounded = intdiv(abs($product) + 5000, 10000);

        return new self($product < 0 ? -$rounded : $rounded, $this->currency);
    }

    public function negate(): self
    {
        return new self(-$this->minor, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minor === $other->minor;
    }

    public function toDecimal(): string
    {
        $exponent = $this->exponent();
        $digits = str_pad((string) abs($this->minor), $exponent + 1, '0', STR_PAD_LEFT);
        $sign = $this->minor < 0 ? '-' : '';

        if ($exponent === 0) {
            return $sign.$digits;
        }

        return $sign.substr($digits, 0, -$exponent).'.'.substr($digits, -$exponent);
    }

    public function format(): string
    {
        $exponent = $this->exponent();
        [$whole, $fraction] = array_pad(explode('.', ltrim($this->toDecimal(), '-')), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $sign = $this->minor < 0 ? '-' : '';

        return "{$this->currency} {$sign}{$whole}".($exponent > 0 ? ".{$fraction}" : '');
    }

    public function jsonSerialize(): array
    {
        return ['minor' => $this->minor, 'currency' => $this->currency];
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Cannot combine {$this->currency} and {$other->currency}.");
        }
    }
}
