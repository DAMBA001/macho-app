<?php

namespace App\Services\Network;

use App\Enums\RouterMode;
use App\Models\RouterConnection;

/**
 * The RouterOS 7 script that brings up the management tunnel, the
 * management user and the RADIUS client.
 */
class RouterSetupScript
{
    public const INTERFACE = 'macho-mgmt';

    public const GROUP = 'macho-mgmt';

    public const TAG = 'macho-billing';

    public function __construct(
        private readonly TunnelPeerManager $peers,
        private readonly TunnelAddressAllocator $addresses,
    ) {}

    public function assertConfigured(): void
    {
        $this->endpointHost();
        $this->port('network.wireguard.endpoint_port');
        $this->radiusAddress();
        $this->port('network.radius.auth_port');
        $this->port('network.radius.accounting_port');
        $this->port('network.radius.coa_port');
        $this->peers->serverPublicKey();
    }

    public function generate(RouterConnection $connection): string
    {
        $this->assertConfigured();

        $tunnelIp = (string) $connection->tunnel_ip;

        if (! $this->addresses->isRouterAddress($tunnelIp)) {
            throw new NetworkException('This router has no valid tunnel address.');
        }

        $privateKey = WireGuardKeys::assertValid($connection->tunnel_private_key);
        $network = $this->addresses->network();
        $server = $this->addresses->serverAddress();
        $radius = $this->radiusAddress();
        $allowed = $server.'/32';

        if ($radius !== $server) {
            $allowed .= ','.$radius.'/32';
        }

        $policy = $connection->mode === RouterMode::Managed
            ? 'read,write,test,sensitive,reboot,api'
            : 'read,test,api';

        $q = RouterOsScript::quote(...);
        $tag = $q(self::TAG);
        $interface = $q(self::INTERFACE);
        $group = $q(self::GROUP);

        $script = new RouterOsScript;
        $script->comment('Router setup for RouterOS 7. Creates the management tunnel, management user and RADIUS client.');
        $script->raw(':if ([:pick [/system resource get version] 0 2] != "7.") do={ :error "RouterOS 7 is required." }');
        $script->blank();

        $script->comment('Remove an earlier setup made by this platform.');
        $script->raw("/ip firewall filter remove [find comment={$tag}]");
        $script->raw("/radius remove [find comment={$tag}]");
        $script->raw("/user remove [find group={$group}]");
        $script->raw("/user group remove [find name={$group}]");
        $script->raw("/ip address remove [find comment={$tag}]");
        $script->raw("/interface wireguard peers remove [find comment={$tag}]");
        $script->raw("/interface wireguard remove [find name={$interface}]");
        $script->blank();

        $script->comment('Management tunnel.');
        $script->command('/interface wireguard add', [
            'name' => self::INTERFACE,
            'private-key' => $privateKey,
            'mtu' => (int) config('network.wireguard.mtu', 1420),
            'comment' => self::TAG,
        ]);
        $script->command('/interface wireguard peers add', [
            'interface' => self::INTERFACE,
            'public-key' => $this->peers->serverPublicKey(),
            'endpoint-address' => $this->endpointHost(),
            'endpoint-port' => $this->port('network.wireguard.endpoint_port'),
            'allowed-address' => $allowed,
            'persistent-keepalive' => max(0, (int) config('network.wireguard.keepalive', 25)).'s',
            'comment' => self::TAG,
        ]);
        $script->command('/ip address add', [
            'address' => $tunnelIp.'/'.$network->prefix,
            'interface' => self::INTERFACE,
            'comment' => self::TAG,
        ]);
        $script->blank();

        $script->comment('Management user, reachable only from the tunnel server.');
        $script->command('/user group add', [
            'name' => self::GROUP,
            'policy' => $policy,
            'comment' => self::TAG,
        ]);
        $script->command('/user add', [
            'name' => (string) $connection->api_username,
            'group' => self::GROUP,
            'password' => (string) $connection->api_password,
            'address' => $server.'/32',
            'comment' => self::TAG,
        ]);
        $script->command('/ip service set api', [
            'disabled' => false,
            'port' => (int) $connection->api_port,
        ]);

        foreach (array_unique([$server, $radius]) as $source) {
            $rule = '/ip firewall filter add'
                .' chain='.$q('input')
                .' in-interface='.$interface
                .' src-address='.$q($source.'/32')
                .' action='.$q('accept')
                .' comment='.$tag;
            $script->raw('{ :local first [/ip firewall filter find where dynamic=no]; :if ([:len $first] > 0) do={ '.$rule.' place-before=[:pick $first 0] } else={ '.$rule.' } }');
        }
        $script->blank();

        $script->comment('RADIUS client.');
        $script->command('/radius add', [
            'service' => 'ppp,hotspot',
            'address' => $radius,
            'secret' => (string) $connection->radius_secret,
            'authentication-port' => $this->port('network.radius.auth_port'),
            'accounting-port' => $this->port('network.radius.accounting_port'),
            'src-address' => $tunnelIp,
            'timeout' => '3s',
            'comment' => self::TAG,
        ]);
        $script->command('/radius incoming set', [
            'accept' => true,
            'port' => $this->port('network.radius.coa_port'),
        ]);
        $script->blank();
        $script->raw(':put "Router setup finished. The tunnel should come online within a minute."');

        return $script->toString();
    }

    private function endpointHost(): string
    {
        $host = trim((string) config('network.wireguard.endpoint_host'));

        if ($host === '' || ! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $host)) {
            throw new NetworkException('The WireGuard endpoint host is not configured.');
        }

        return $host;
    }

    private function radiusAddress(): string
    {
        $address = config('network.radius.address') ?: $this->addresses->serverAddress();

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || ! $this->addresses->network()->contains((string) $address)) {
            throw new NetworkException('The RADIUS address must be an IPv4 address inside the tunnel range.');
        }

        return (string) $address;
    }

    private function port(string $key): int
    {
        $port = (int) config($key);

        if ($port < 1 || $port > 65535) {
            throw new NetworkException('A network port setting is invalid.');
        }

        return $port;
    }
}
