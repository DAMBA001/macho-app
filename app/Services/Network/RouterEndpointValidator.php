<?php

namespace App\Services\Network;

use App\Models\RouterConnection;
use App\Tenancy\TenantContext;
use Closure;
use InvalidArgumentException;

/**
 * Decides which router hosts and ports the platform may connect to.
 */
class RouterEndpointValidator
{
    /** Ranges that are never reachable, even when allowlisted. */
    private const BLOCKED_NETWORKS = [
        '0.0.0.0/8',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.31.196.0/24',
        '192.52.193.0/24',
        '192.88.99.0/24',
        '192.175.48.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        '::/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /** Private ranges that an operator may open with allowed_networks. */
    private const PRIVATE_NETWORKS = [
        '10.0.0.0/8',
        '100.64.0.0/10',
        '172.16.0.0/12',
        '192.168.0.0/16',
        'fc00::/7',
    ];

    private const BLOCKED_SUFFIXES = ['localhost', 'local', 'internal', 'localdomain', 'home.arpa', 'lan', 'intranet'];

    /** Account whose tunnel addresses may be used, when it differs from the active one. */
    private ?int $accountId = null;

    /** @return array<string, list<mixed>> */
    public function rules(string $hostField = 'host', string $portField = 'ssh_port'): array
    {
        return [
            $hostField => ['bail', 'required', 'string', 'max:253', $this->rule(fn (mixed $value) => $this->resolveHost((string) $value))],
            $portField => ['bail', 'required', 'integer', 'min:1', 'max:65535', $this->rule(fn (mixed $value) => $this->validatePort((int) $value))],
        ];
    }

    /**
     * Validate an endpoint and return the IP address to connect to.
     *
     * @throws InvalidArgumentException
     */
    public function validate(string $host, int $port, ?int $accountId = null): string
    {
        $this->validatePort($port);
        $this->accountId = $accountId;

        try {
            return $this->resolveHost($host);
        } finally {
            $this->accountId = null;
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function resolveHost(string $host): string
    {
        $host = strtolower(trim($host));

        if ($host === '' || strlen($host) > 253) {
            throw new InvalidArgumentException('Enter a valid router IP address or hostname.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->assertAllowedAddress($host);

            return $host;
        }

        $hostname = rtrim($host, '.');
        $this->assertHostname($hostname);

        $addresses = $this->lookup($hostname);

        if ($addresses === []) {
            throw new InvalidArgumentException('The router hostname could not be resolved.');
        }

        foreach ($addresses as $address) {
            $this->assertAllowedAddress($address);
        }

        return $addresses[0];
    }

    /**
     * @throws InvalidArgumentException
     */
    public function validatePort(int $port): void
    {
        foreach ($this->portRanges() as [$from, $to]) {
            if ($port >= $from && $port <= $to) {
                return;
            }
        }

        $allowed = $this->describePorts();

        throw new InvalidArgumentException($allowed === ''
            ? 'No router SSH ports are allowed.'
            : "The router SSH port must be one of: {$allowed}.");
    }

    public function describePorts(): string
    {
        return implode(', ', array_map(
            fn (array $range) => $range[0] === $range[1] ? (string) $range[0] : "{$range[0]}-{$range[1]}",
            $this->portRanges()
        ));
    }

    /** @return list<string> */
    protected function lookup(string $hostname): array
    {
        $addresses = @gethostbynamel($hostname) ?: [];

        foreach (@dns_get_record($hostname, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    private function assertHostname(string $hostname): void
    {
        $pattern = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

        if (! preg_match($pattern, $hostname)) {
            throw new InvalidArgumentException('Enter a valid router IP address or hostname.');
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if ($hostname === $suffix || str_ends_with($hostname, '.'.$suffix)) {
                throw new InvalidArgumentException('This router address is not allowed.');
            }
        }
    }

    private function assertAllowedAddress(string $address): void
    {
        $binary = @inet_pton($address);

        if ($binary === false) {
            throw new InvalidArgumentException('Enter a valid router IP address or hostname.');
        }

        // Treat IPv4-mapped IPv6 addresses as the IPv4 address they carry.
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
            $binary = substr($binary, 12);
        }

        if ($this->inAny($binary, self::BLOCKED_NETWORKS)) {
            throw new InvalidArgumentException('This router address is not allowed.');
        }

        if ($this->inAny($binary, self::PRIVATE_NETWORKS)) {
            if ($this->inAny($binary, (array) config('router_access.allowed_networks', []))) {
                $this->assertTunnelAddressOwned($binary);

                return;
            }

            throw new InvalidArgumentException('Private router addresses are not allowed. Use a public address or an approved management network.');
        }

        if (strlen($binary) === 16 && ! $this->inNetwork($binary, '2000::/3')) {
            throw new InvalidArgumentException('This router address is not allowed.');
        }
    }

    /**
     * The WireGuard tunnel range is shared by every workspace. Inside it,
     * only a tunnel address assigned to one of this workspace's routers is allowed.
     */
    private function assertTunnelAddressOwned(string $binary): void
    {
        if (strlen($binary) !== 4) {
            return;
        }

        $address = (string) inet_ntop($binary);
        $tunnels = app(TunnelAddressAllocator::class);

        try {
            $network = $tunnels->network();
        } catch (NetworkException) {
            return;
        }

        if (! $network->contains($address)) {
            return;
        }

        $tenant = app(TenantContext::class);
        $accountId = $this->accountId ?? $tenant->id();

        $owned = $accountId !== null
            && $tunnels->isRouterAddress($address)
            && $tenant->runAs($accountId, fn () => RouterConnection::query()
                ->where('account_id', $accountId)
                ->where('tunnel_ip', $address)
                ->exists());

        if (! $owned) {
            throw new InvalidArgumentException('Use the tunnel address of one of your own connected routers.');
        }
    }

    /** @param list<string> $networks */
    private function inAny(string $binary, array $networks): bool
    {
        foreach ($networks as $network) {
            if ($this->inNetwork($binary, (string) $network)) {
                return true;
            }
        }

        return false;
    }

    private function inNetwork(string $binary, string $network): bool
    {
        [$base, $prefix] = array_pad(explode('/', trim($network), 2), 2, null);
        $baseBinary = @inet_pton((string) $base);

        if ($baseBinary === false || strlen($baseBinary) !== strlen($binary)) {
            return false;
        }

        $bits = strlen($binary) * 8;

        if ($prefix !== null && ! ctype_digit($prefix)) {
            return false;
        }

        $prefix = $prefix === null ? $bits : (int) $prefix;

        if ($prefix > $bits) {
            return false;
        }

        $bytes = intdiv($prefix, 8);

        if (substr($binary, 0, $bytes) !== substr($baseBinary, 0, $bytes)) {
            return false;
        }

        $remainder = $prefix % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($binary[$bytes]) & $mask) === (ord($baseBinary[$bytes]) & $mask);
    }

    /** @return list<array{int, int}> */
    private function portRanges(): array
    {
        $ranges = [];

        foreach ((array) config('router_access.allowed_ports', []) as $entry) {
            if (! preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', trim((string) $entry), $matches)) {
                continue;
            }

            $from = (int) $matches[1];
            $to = isset($matches[2]) ? (int) $matches[2] : $from;

            if ($from >= 1 && $to <= 65535 && $from <= $to) {
                $ranges[] = [$from, $to];
            }
        }

        return $ranges;
    }

    private function rule(Closure $check): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($check): void {
            try {
                $check($value);
            } catch (InvalidArgumentException $exception) {
                $fail($exception->getMessage());
            }
        };
    }
}
