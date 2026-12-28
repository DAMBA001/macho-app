<?php

namespace App\Services\Network;

use App\Models\RouterConnection;
use Closure;

/**
 * Records commands instead of contacting a router. Follows the same
 * read-only and tunnel rules as the real client.
 */
class FakeRouterClient extends GuardedRouterClient
{
    /** @var list<array{host: string, command: string, arguments: array<string, scalar>}> */
    public array $commands = [];

    /** @var array<string, list<array<string, mixed>>|Closure|string> */
    private array $responses = [];

    public bool $offline = false;

    /** Replaces the default configuration export. */
    public ?string $export = null;

    /** @var array<int, true> */
    private array $rebooted = [];

    /** @var array<int, array<string, string>> */
    private array $clocks = [];

    /** @var array<int, array<string, string>> */
    private array $ntp = [];

    /**
     * @param  list<array<string, mixed>>|Closure  $response
     */
    public function respond(string $command, array|Closure $response): self
    {
        $this->responses[self::normalize($command)] = $response;

        return $this;
    }

    public function fail(string $command, string $message = 'The router rejected the command.'): self
    {
        $this->responses[self::normalize($command)] = $message;

        return $this;
    }

    /** @return list<string> */
    public function executed(): array
    {
        return array_column($this->commands, 'command');
    }

    protected function send(RouterConnection $connection, string $host, string $path, array $arguments): array
    {
        if ($this->offline) {
            throw new NetworkException('The router could not be reached over the tunnel.');
        }

        $this->commands[] = ['host' => $host, 'command' => $path, 'arguments' => $arguments];
        $response = $this->responses[$path] ?? null;

        if (is_string($response)) {
            throw new NetworkException($response);
        }

        if ($response instanceof Closure) {
            return $response($arguments);
        }

        if ($response !== null) {
            return $response;
        }

        $id = (int) $connection->mikrotik_device_id;

        return match ($path) {
            '/system/identity/print' => [['name' => 'FakeRouter'.$id]],
            '/system/resource/print' => [[
                'version' => '7.16 (stable)',
                'board-name' => 'CHR',
                'cpu-load' => '12',
                'total-memory' => '1073741824',
                'free-memory' => '805306368',
                'uptime' => isset($this->rebooted[$id]) ? '5s' : '3d4h12m30s',
            ]],
            '/system/reboot' => $this->reboot($id),
            '/system/clock/print' => [$this->clocks[$id] ?? [
                'date' => '2026-01-01',
                'time' => '00:00:00',
                'time-zone-name' => 'manual',
                'time-zone-autodetect' => 'true',
            ]],
            '/system/clock/set' => $this->setClock($id, $arguments),
            '/system/ntp/client/print' => [$this->ntp[$id] ?? ['enabled' => 'false', 'servers' => '']],
            '/system/ntp/client/set' => $this->setNtp($id, $arguments),
            '/log/print' => $this->logs($id),
            '/execute' => ($arguments['script'] ?? null) === self::EXPORT_SCRIPT ? [['ret' => $this->export ?? $this->defaultExport($connection)]] : [],
            '/interface/print' => array_map(
                fn (int $port) => ['.id' => '*'.$port, 'name' => 'ether'.$port, 'type' => 'ether', 'running' => 'true'],
                range(1, 8),
            ),
            default => str_ends_with($path, '/add') ? [['ret' => '*'.count($this->commands)]] : [],
        };
    }

    /** @return list<array<string, mixed>> */
    private function reboot(int $id): array
    {
        $this->rebooted[$id] = true;

        return [];
    }

    /**
     * @param  array<string, scalar>  $arguments
     * @return list<array<string, mixed>>
     */
    private function setClock(int $id, array $arguments): array
    {
        $this->clocks[$id] = array_map(self::value(...), $arguments) + ($this->clocks[$id] ?? [
            'date' => '2026-01-01',
            'time' => '00:00:00',
            'time-zone-name' => 'manual',
            'time-zone-autodetect' => 'true',
        ]);

        return [];
    }

    /**
     * @param  array<string, scalar>  $arguments
     * @return list<array<string, mixed>>
     */
    private function setNtp(int $id, array $arguments): array
    {
        $this->ntp[$id] = array_map(self::value(...), $arguments) + ($this->ntp[$id] ?? ['enabled' => 'false', 'servers' => '']);

        return [];
    }

    private static function value(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /** @return list<array<string, string>> */
    private function logs(int $id): array
    {
        $entries = [
            ['system,info', 'router rebooted'],
            ['interface,info', 'ether1 link up (speed 1G, full duplex)'],
            ['wireguard,info', 'macho-mgmt: handshake for peer completed'],
            ['dhcp,info', 'dhcp1 assigned 10.10.2.20 for AA:BB:CC:DD:EE:FF'],
            ['pppoe,ppp,info', 'pppoe-in1: connected'],
            ['system,warning', 'ntp client: no servers configured'],
        ];

        if (isset($this->rebooted[$id])) {
            $entries[] = ['system,info', 'router rebooted by admin'];
        }

        $rows = [];
        $start = now($this->clocks[$id]['time-zone-name'] ?? RouterOperations::timezone(null))->subMinutes(count($entries));

        foreach ($entries as $index => [$topics, $message]) {
            $rows[] = [
                '.id' => '*'.dechex($index + 1),
                'time' => $start->copy()->addMinutes($index)->format('Y-m-d H:i:s'),
                'topics' => $topics,
                'message' => $message,
            ];
        }

        return $rows;
    }

    private function defaultExport(RouterConnection $connection): string
    {
        return implode("\n", [
            '# '.now()->format('Y-m-d H:i:s').' by RouterOS 7.16',
            '# model = CHR',
            '/interface wireguard add name=macho-mgmt comment=macho-billing',
            '/ip address add address='.$connection->tunnel_ip.'/16 interface=macho-mgmt comment=macho-billing',
            '/radius add service=ppp,hotspot address=10.200.0.1 comment=macho-billing',
            '/system identity set name=FakeRouter'.$connection->mikrotik_device_id,
            '',
        ]);
    }
}
