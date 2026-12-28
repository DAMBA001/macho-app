<?php

namespace App\Services\Network;

use App\Contracts\RouterClient;
use App\Enums\RouterMode;
use App\Models\RouterConnection;
use App\Tenancy\TenantContext;

/**
 * Enforces the rules every RouterClient follows: the connection must belong
 * to the active account, writes need managed mode, and only the stored
 * tunnel address is contacted.
 */
abstract class GuardedRouterClient implements RouterClient
{
    private const READ_VERBS = ['print', 'get'];

    public function __construct(private readonly TunnelAddressAllocator $addresses) {}

    public function execute(RouterConnection $connection, string $command, array $arguments = []): array
    {
        $path = self::normalize($command);
        $arguments = self::arguments($arguments);
        $stored = $this->stored($connection);

        if (! self::isRead($path) && $stored->mode !== RouterMode::Managed) {
            throw new NetworkException('This router is in read-only mode. Switch it to managed mode to make changes.');
        }

        if (! $this->addresses->isRouterAddress($stored->tunnel_ip)
            || blank($stored->api_username)
            || blank($stored->api_password)) {
            throw new NetworkException('This router has no tunnel connection yet.');
        }

        return $this->send($stored, (string) $stored->tunnel_ip, $path, $arguments);
    }

    public static function normalize(string $command): string
    {
        $segments = preg_split('#[/ ]+#', trim($command), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($segments) < 2) {
            throw new NetworkException('The router command is invalid.');
        }

        foreach ($segments as $segment) {
            if (! preg_match('/^[a-z0-9][a-z0-9-]*$/', $segment)) {
                throw new NetworkException('The router command is invalid.');
            }
        }

        return '/'.implode('/', $segments);
    }

    public static function isRead(string $path): bool
    {
        $verb = substr($path, (int) strrpos($path, '/') + 1);

        return in_array($verb, self::READ_VERBS, true);
    }

    /**
     * @param  array<string, scalar>  $arguments
     * @return list<array<string, mixed>>
     */
    abstract protected function send(RouterConnection $connection, string $host, string $path, array $arguments): array;

    private function stored(RouterConnection $connection): RouterConnection
    {
        // Resolved per call: the client outlives the scoped tenant context in queue workers.
        $accountId = app(TenantContext::class)->require();

        $stored = $connection->exists
            ? RouterConnection::query()->where('account_id', $accountId)->find($connection->getKey())
            : null;

        if ($stored === null) {
            throw new NetworkException('This router connection is not available.');
        }

        return $stored;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, scalar>
     */
    private static function arguments(array $arguments): array
    {
        foreach ($arguments as $name => $value) {
            if (! is_string($name) || ! preg_match('/^\??\.?[a-z][a-z0-9-]*$/', $name) || ! is_scalar($value)) {
                throw new NetworkException('A router command argument is invalid.');
            }

            // "file" on print writes a file on the router.
            if ($name === 'file') {
                throw new NetworkException('A router command argument is invalid.');
            }
        }

        return $arguments;
    }
}
