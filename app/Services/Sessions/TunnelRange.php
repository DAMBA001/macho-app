<?php

namespace App\Services\Sessions;

/**
 * The private IPv4 range used by router tunnels. The first host is the server.
 */
final class TunnelRange
{
    private function __construct(private readonly int $base, private readonly int $size) {}

    public static function configured(): self
    {
        $range = trim((string) config('network.tunnel.range'));

        if (! preg_match('#^([0-9.]+)/(\d{1,2})$#', $range, $matches)
            || filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || (int) $matches[2] < 8 || (int) $matches[2] > 29) {
            throw new SessionDisconnectException('The router tunnel range is not configured correctly.');
        }

        $prefix = (int) $matches[2];
        $mask = (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
        $base = ip2long($matches[1]) & $mask;

        $private = ($base >> 24) === 10
            || (($base >> 20) === 0xAC1 && $prefix >= 12)
            || (($base >> 16) === 0xC0A8 && $prefix >= 16);

        if (! $private) {
            throw new SessionDisconnectException('The router tunnel range is not configured correctly.');
        }

        return new self($base, 1 << (32 - $prefix));
    }

    public function serverAddress(): string
    {
        return long2ip($this->base + 1);
    }

    public function isRouterAddress(?string $address): bool
    {
        if ($address === null || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        $value = ip2long($address);

        return $value > $this->base + 1 && $value < $this->base + $this->size - 1
            && $address !== config('network.radius.address');
    }

    public function radiusAddress(): string
    {
        return (string) (config('network.radius.address') ?: $this->serverAddress());
    }
}
