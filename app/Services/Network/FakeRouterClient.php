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

        return match ($path) {
            '/system/identity/print' => [['name' => 'FakeRouter'.$connection->mikrotik_device_id]],
            '/system/resource/print' => [['version' => '7.16 (stable)', 'board-name' => 'CHR']],
            '/interface/print' => array_map(
                fn (int $port) => ['.id' => '*'.$port, 'name' => 'ether'.$port, 'type' => 'ether', 'running' => 'true'],
                range(1, 8),
            ),
            default => str_ends_with($path, '/add') ? [['ret' => '*'.count($this->commands)]] : [],
        };
    }
}
