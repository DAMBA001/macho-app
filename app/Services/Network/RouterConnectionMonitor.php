<?php

namespace App\Services\Network;

use App\Contracts\RouterClient;
use App\Enums\RouterConnectionStatus;
use App\Events\RouterCameOnline;
use App\Events\RouterWentOffline;
use App\Models\RouterConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Checks whether a router answers over its tunnel and records its identity.
 */
class RouterConnectionMonitor
{
    public function __construct(
        private readonly RouterClient $client,
        private readonly TunnelPeerManager $peers,
        private readonly RouterHealth $health,
    ) {}

    public function check(RouterConnection $connection): RouterConnection
    {
        if ($connection->setup_token_hash !== null || $connection->tunnel_ip === null) {
            throw new NetworkException('Run the setup command on the router first.');
        }

        $handshake = $this->handshake($connection);
        $error = null;
        $identity = [];
        $resource = [];

        try {
            $identity = $this->client->execute($connection, '/system/identity/print')[0] ?? [];
            $resource = $this->client->execute($connection, '/system/resource/print')[0] ?? [];
        } catch (NetworkException $exception) {
            $error = $exception->getMessage();
        }

        return DB::transaction(function () use ($connection, $handshake, $error, $identity, $resource): RouterConnection {
            $stored = RouterConnection::query()->lockForUpdate()->find($connection->getKey());

            if ($stored === null) {
                throw new NetworkException('This router connection is not available.');
            }

            // The connection was reset while the check ran.
            if ($stored->tunnel_public_key !== $connection->tunnel_public_key) {
                return $stored;
            }

            $previous = $stored->status;
            $router = $stored->router;

            if ($handshake !== null) {
                $stored->last_handshake_at = $handshake;
            }

            if ($error === null) {
                $stored->status = RouterConnectionStatus::Online;
                $stored->last_error = null;
                $stored->provisioned_at ??= now();
                $this->health->remember($stored, $resource);

                $router?->forceFill(array_filter([
                    'router_identity' => $this->text($identity['name'] ?? null),
                    'routeros_version' => $this->text($resource['version'] ?? null),
                    'board_name' => $this->text($resource['board-name'] ?? null),
                ]))->save();
            } else {
                $stored->last_error = $error;

                if ($stored->provisioned_at !== null) {
                    $stored->status = RouterConnectionStatus::Offline;
                } elseif (str_contains($error, 'refused the management login')) {
                    $stored->status = RouterConnectionStatus::Failed;
                }
            }

            $stored->save();

            if ($router !== null && $previous !== $stored->status) {
                if ($stored->status === RouterConnectionStatus::Online) {
                    RouterCameOnline::dispatch($router);
                } elseif ($previous === RouterConnectionStatus::Online && $stored->status === RouterConnectionStatus::Offline) {
                    RouterWentOffline::dispatch($router);
                }
            }

            return $stored;
        });
    }

    private function handshake(RouterConnection $connection): ?CarbonImmutable
    {
        try {
            $time = $this->peers->handshakes()[(string) $connection->tunnel_public_key] ?? 0;
        } catch (NetworkException) {
            return null;
        }

        return $time > 0 ? CarbonImmutable::createFromTimestampUTC($time) : null;
    }

    private function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 255) : null;
    }
}
