<?php

namespace App\Services\Network;

use App\Contracts\RouterClient;
use App\Models\RouterConnection;
use App\Services\Hotspot\PortalAddress;

/**
 * Fixed PPPoE and Hotspot templates. PPPoE always takes the first half of
 * the service subnet and Hotspot the second, so either can be added later.
 */
class RouterServiceTemplates
{
    public const SERVICES = ['pppoe', 'hotspot'];

    public const PPPOE = 'macho-pppoe';

    public const HOTSPOT = 'macho-hotspot';

    public function __construct(
        private readonly RouterClient $client,
        private readonly TunnelAddressAllocator $addresses,
    ) {}

    /**
     * @return array{services: list<string>, ports: list<string>, subnet: string}
     */
    public function validate(array $services, array $ports, ?string $subnet): array
    {
        $services = array_values(array_unique($services));

        if ($services === [] || array_diff($services, self::SERVICES) !== []) {
            throw new NetworkException('Choose PPPoE, Hotspot or both.');
        }

        $ports = array_values(array_unique(array_map(fn ($port) => is_string($port) ? trim($port) : '', $ports)));

        if ($ports === [] || count($ports) > (int) config('network.services.max_ports', 24)) {
            throw new NetworkException('Choose between 1 and '.(int) config('network.services.max_ports', 24).' router ports.');
        }

        foreach ($ports as $port) {
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $port)
                || in_array($port, [RouterSetupScript::INTERFACE, self::HOTSPOT], true)) {
                throw new NetworkException('One of the router ports is invalid.');
            }
        }

        $network = Ipv4Network::parse(filled($subnet) ? $subnet : (string) config('network.services.default_subnet'));

        if (! $network->isPrivate() || $network->prefix < 16 || $network->prefix > 27) {
            throw new NetworkException('Use a private subnet between /16 and /27.');
        }

        if ($network->overlaps($this->addresses->network())) {
            throw new NetworkException('The service subnet overlaps the management tunnel range.');
        }

        return ['services' => $services, 'ports' => $ports, 'subnet' => $network->cidr()];
    }

    /**
     * @param  list<string>  $services
     * @param  list<string>  $ports
     * @return list<string> Steps applied.
     */
    public function apply(RouterConnection $connection, array $services, array $ports, string $subnet): array
    {
        $this->assertPortsUsable($connection, $ports, in_array('hotspot', $services, true));

        $network = Ipv4Network::parse($subnet);
        $steps = [];

        // Both services share the Hotspot bridge when configured together.
        $hotspot = in_array('hotspot', $services, true) || $this->usesHotspotBridge($connection, $ports);

        if (in_array('hotspot', $services, true)) {
            $steps = [...$steps, ...$this->hotspot($connection, $ports, $network->half(1))];
        }

        if (in_array('pppoe', $services, true)) {
            $steps = [...$steps, ...$this->pppoe($connection, $hotspot ? [self::HOTSPOT] : $ports, $network->half(0))];
        }

        $this->upsert($connection, '/ip/firewall/nat', ['comment' => RouterSetupScript::TAG.'-services'], [
            'chain' => 'srcnat',
            'src-address' => $network->cidr(),
            'action' => 'masquerade',
            'comment' => RouterSetupScript::TAG.'-services',
        ]);
        $steps[] = 'NAT for '.$network->cidr();

        return $steps;
    }

    /** @param list<string> $ports */
    private function assertPortsUsable(RouterConnection $connection, array $ports, bool $hotspot): void
    {
        $interfaces = array_column($this->client->execute($connection, '/interface/print'), 'name');
        $bridgePorts = $this->client->execute($connection, '/interface/bridge/port/print');
        $uplinks = $this->uplinks($connection);

        foreach ($ports as $port) {
            if (! in_array($port, $interfaces, true)) {
                throw new NetworkException("Port {$port} does not exist on this router.");
            }

            if (in_array($port, $uplinks, true)) {
                throw new NetworkException("Port {$port} carries the router's internet connection. Choose another port.");
            }

            foreach ($bridgePorts as $member) {
                if (($member['interface'] ?? null) === $port && ($member['bridge'] ?? null) !== self::HOTSPOT) {
                    $bridge = $member['bridge'] ?? 'a bridge';
                    throw new NetworkException("Port {$port} is part of {$bridge}. Choose that bridge or remove the port from it first.");
                }
            }

            if ($hotspot && in_array($port, array_column($bridgePorts, 'bridge'), true)) {
                throw new NetworkException("Port {$port} is a bridge with its own ports. Choose its member ports instead.");
            }
        }
    }

    /** @return list<string> */
    private function uplinks(RouterConnection $connection): array
    {
        $routes = $this->client->execute($connection, '/ip/route/print', ['?dst-address' => '0.0.0.0/0']);
        $uplinks = [];

        foreach ($routes as $route) {
            $gateway = (string) ($route['immediate-gw'] ?? $route['gateway'] ?? '');
            $uplinks[] = str_contains($gateway, '%') ? substr($gateway, strpos($gateway, '%') + 1) : $gateway;
        }

        return $uplinks;
    }

    /** @param list<string> $ports */
    private function usesHotspotBridge(RouterConnection $connection, array $ports): bool
    {
        foreach ($this->client->execute($connection, '/interface/bridge/port/print') as $member) {
            if (($member['bridge'] ?? null) === self::HOTSPOT && in_array($member['interface'] ?? null, $ports, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $interfaces
     * @return list<string>
     */
    private function pppoe(RouterConnection $connection, array $interfaces, Ipv4Network $network): array
    {
        $this->upsert($connection, '/ip/pool', ['name' => self::PPPOE], [
            'name' => self::PPPOE,
            'ranges' => $this->poolRange($network),
        ]);
        $this->upsert($connection, '/ppp/profile', ['name' => self::PPPOE], [
            'name' => self::PPPOE,
            'local-address' => $network->host(1),
            'remote-address' => self::PPPOE,
        ]);
        $this->client->execute($connection, '/ppp/aaa/set', [
            'use-radius' => true,
            'accounting' => true,
            'interim-update' => $this->interim(),
        ]);

        foreach ($interfaces as $interface) {
            $this->upsert($connection, '/interface/pppoe-server/server', ['interface' => $interface], [
                'service-name' => self::PPPOE,
                'interface' => $interface,
                'default-profile' => self::PPPOE,
                'authentication' => 'pap,chap,mschap2',
                'disabled' => false,
            ]);
        }

        return ['PPPoE on '.implode(', ', $interfaces).' using '.$network->cidr()];
    }

    /**
     * @param  list<string>  $ports
     * @return list<string>
     */
    private function hotspot(RouterConnection $connection, array $ports, Ipv4Network $network): array
    {
        $gateway = $network->host(1);

        $this->upsert($connection, '/interface/bridge', ['name' => self::HOTSPOT], [
            'name' => self::HOTSPOT,
            'comment' => RouterSetupScript::TAG,
        ]);

        foreach ($ports as $port) {
            // A PPPoE server cannot stay on a port that joins a bridge.
            $moved = $this->client->execute($connection, '/interface/pppoe-server/server/print', ['?interface' => $port]);

            foreach ($moved as $server) {
                if (($server['service-name'] ?? null) !== self::PPPOE) {
                    throw new NetworkException("Port {$port} already runs another PPPoE server.");
                }

                $this->client->execute($connection, '/interface/pppoe-server/server/remove', ['.id' => $server['.id']]);
                $this->upsert($connection, '/interface/pppoe-server/server', ['interface' => self::HOTSPOT], [
                    'service-name' => self::PPPOE,
                    'interface' => self::HOTSPOT,
                    'default-profile' => self::PPPOE,
                    'authentication' => 'pap,chap,mschap2',
                    'disabled' => false,
                ]);
            }

            $this->upsert($connection, '/interface/bridge/port', ['interface' => $port], [
                'bridge' => self::HOTSPOT,
                'interface' => $port,
            ]);
        }

        $this->upsert($connection, '/ip/address', ['interface' => self::HOTSPOT], [
            'address' => $gateway.'/'.$network->prefix,
            'interface' => self::HOTSPOT,
            'comment' => RouterSetupScript::TAG.'-hotspot',
        ]);
        $this->upsert($connection, '/ip/pool', ['name' => self::HOTSPOT], [
            'name' => self::HOTSPOT,
            'ranges' => $this->poolRange($network),
        ]);
        $this->upsert($connection, '/ip/dhcp-server', ['name' => self::HOTSPOT], [
            'name' => self::HOTSPOT,
            'interface' => self::HOTSPOT,
            'address-pool' => self::HOTSPOT,
            'lease-time' => '1h',
            'disabled' => false,
        ]);
        $this->upsert($connection, '/ip/dhcp-server/network', ['comment' => RouterSetupScript::TAG.'-hotspot'], [
            'address' => $network->cidr(),
            'gateway' => $gateway,
            'dns-server' => (string) config('network.services.dns_servers'),
            'comment' => RouterSetupScript::TAG.'-hotspot',
        ]);
        $this->upsert($connection, '/ip/hotspot/profile', ['name' => self::HOTSPOT], [
            'name' => self::HOTSPOT,
            'hotspot-address' => $gateway,
            'login-by' => 'http-chap,http-pap,cookie',
            'use-radius' => true,
            'radius-accounting' => true,
            'radius-interim-update' => 'received',
        ]);
        $this->upsert($connection, '/ip/hotspot', ['name' => self::HOTSPOT], [
            'name' => self::HOTSPOT,
            'interface' => self::HOTSPOT,
            'address-pool' => self::HOTSPOT,
            'profile' => self::HOTSPOT,
            'disabled' => false,
        ]);

        $steps = ['Hotspot on '.implode(', ', $ports).' using '.$network->cidr()];

        if (($host = $this->walledGarden($connection)) !== null) {
            $steps[] = 'Captive portal '.$host.' allowed before login';
        }

        return $steps;
    }

    /** Let customers reach the captive portal before they log in. */
    private function walledGarden(RouterConnection $connection): ?string
    {
        $portal = app(PortalAddress::class);
        $host = $portal->host();

        if ($host === null) {
            return null;
        }

        $comment = RouterSetupScript::TAG.'-portal';

        $this->upsert($connection, '/ip/hotspot/walled-garden', ['comment' => $comment], [
            'server' => self::HOTSPOT,
            'dst-host' => $host,
            'action' => 'allow',
            'disabled' => false,
            'comment' => $comment,
        ]);

        // The HTTP walled garden does not cover HTTPS, so allow the address too.
        $destination = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? ['dst-address' => $host]
            : ['dst-host' => $host];

        $this->upsert($connection, '/ip/hotspot/walled-garden/ip', ['comment' => $comment], [
            'server' => self::HOTSPOT,
            ...$destination,
            'protocol' => 'tcp',
            'dst-port' => $portal->port(),
            'action' => 'accept',
            'disabled' => false,
            'comment' => $comment,
        ]);

        return $host;
    }

    /**
     * @param  array<string, string>  $match
     * @param  array<string, scalar>  $attributes
     */
    private function upsert(RouterConnection $connection, string $menu, array $match, array $attributes): void
    {
        $query = [];

        foreach ($match as $key => $value) {
            $query['?'.$key] = $value;
        }

        $existing = $this->client->execute($connection, $menu.'/print', $query);

        if (isset($existing[0]['.id'])) {
            $this->client->execute($connection, $menu.'/set', ['.id' => $existing[0]['.id'], ...$attributes]);

            return;
        }

        $this->client->execute($connection, $menu.'/add', $attributes);
    }

    private function poolRange(Ipv4Network $network): string
    {
        return $network->host(2).'-'.$network->host($network->size() - 2);
    }

    private function interim(): string
    {
        return max(60, (int) config('billing.radius.interim_seconds', 300)).'s';
    }
}
