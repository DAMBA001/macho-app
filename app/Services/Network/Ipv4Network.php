<?php

namespace App\Services\Network;

final class Ipv4Network
{
    private function __construct(
        public readonly int $base,
        public readonly int $prefix,
    ) {}

    public static function parse(string $cidr): self
    {
        if (! preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($cidr), $matches)
            || filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || (int) $matches[2] > 32) {
            throw new NetworkException('Enter an IPv4 subnet such as 10.10.0.0/22.');
        }

        $prefix = (int) $matches[2];
        $mask = $prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;

        return new self(ip2long($matches[1]) & $mask, $prefix);
    }

    public function size(): int
    {
        return 1 << (32 - $this->prefix);
    }

    public function last(): int
    {
        return $this->base + $this->size() - 1;
    }

    public function host(int $offset): string
    {
        return long2ip($this->base + $offset);
    }

    public function contains(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        $value = ip2long($address);

        return $value >= $this->base && $value <= $this->last();
    }

    public function overlaps(self $other): bool
    {
        return $this->base <= $other->last() && $other->base <= $this->last();
    }

    public function isPrivate(): bool
    {
        foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10'] as $range) {
            $private = self::parse($range);

            if ($this->base >= $private->base && $this->last() <= $private->last()) {
                return true;
            }
        }

        return false;
    }

    public function half(int $index): self
    {
        $size = intdiv($this->size(), 2);

        return new self($this->base + $index * $size, $this->prefix + 1);
    }

    public function cidr(): string
    {
        return long2ip($this->base).'/'.$this->prefix;
    }
}
