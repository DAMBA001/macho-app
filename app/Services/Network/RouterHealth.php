<?php

namespace App\Services\Network;

use App\Contracts\RouterClient;
use App\Enums\RouterConnectionStatus;
use App\Models\RouterConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * CPU, memory and uptime readings from /system/resource/print.
 */
class RouterHealth
{
    public function __construct(private readonly RouterClient $client) {}

    /**
     * @param  array<string, mixed>  $resource
     * @return array{cpu: ?int, memory_total: ?int, memory_used: ?int, memory_percent: ?int, uptime: ?int, read_at: int}
     */
    public function remember(RouterConnection $connection, array $resource): array
    {
        $cpu = $this->number($resource['cpu-load'] ?? null);
        $total = $this->number($resource['total-memory'] ?? null);
        $free = $this->number($resource['free-memory'] ?? null);
        $used = $total !== null && $free !== null && $total > 0 ? max(0, $total - $free) : null;

        $reading = [
            'cpu' => $cpu === null ? null : min(100, $cpu),
            'memory_total' => $total,
            'memory_used' => $used,
            'memory_percent' => $used === null ? null : (int) round($used / $total * 100),
            'uptime' => self::seconds($resource['uptime'] ?? null),
            'read_at' => now()->getTimestamp(),
        ];

        Cache::put($this->key($connection), $reading, now()->addDay());

        return $reading;
    }

    /**
     * The latest reading, refreshed from the router when it is stale.
     *
     * @return array{reading: ?array<string, mixed>, error: ?string}
     */
    public function current(RouterConnection $connection): array
    {
        $cached = Cache::get($this->key($connection));
        $cached = is_array($cached) ? $cached : null;
        $fresh = max(0, (int) config('network.health.cache_seconds', 90));

        if ($connection->status !== RouterConnectionStatus::Online || $connection->setup_token_hash !== null) {
            return ['reading' => $cached, 'error' => null];
        }

        if ($cached !== null && now()->getTimestamp() - (int) $cached['read_at'] < $fresh) {
            return ['reading' => $cached, 'error' => null];
        }

        try {
            $resource = $this->client->execute($connection, '/system/resource/print')[0] ?? [];
        } catch (NetworkException $exception) {
            return ['reading' => $cached, 'error' => $exception->getMessage()];
        }

        return ['reading' => $this->remember($connection, $resource), 'error' => null];
    }

    public function forget(RouterConnection $connection): void
    {
        Cache::forget($this->key($connection));
    }

    public static function readAt(array $reading): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC((int) $reading['read_at']);
    }

    /** Parse a RouterOS duration such as 1w2d03:04:05 or 3d4h12m30s. */
    public static function seconds(mixed $value): ?int
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $units = ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1, 'ms' => 0];
        $total = 0;
        $rest = $value;

        if (preg_match('/(\d+):(\d{2}):(\d{2})(?:\.\d+)?$/', $rest, $clock)) {
            $total += (int) $clock[1] * 3600 + (int) $clock[2] * 60 + (int) $clock[3];
            $rest = substr($rest, 0, -strlen($clock[0]));
        }

        if ($rest !== '') {
            if (! preg_match('/^(?:\d+(?:ms|w|d|h|m|s))+$/', $rest)) {
                return null;
            }

            preg_match_all('/(\d+)(ms|w|d|h|m|s)/', $rest, $parts, PREG_SET_ORDER);

            foreach ($parts as [, $amount, $unit]) {
                $total += (int) $amount * $units[$unit];
            }
        }

        return $total;
    }

    public static function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return match (true) {
            $days > 0 => "{$days}d {$hours}h",
            $hours > 0 => "{$hours}h {$minutes}m",
            $minutes > 0 => "{$minutes}m",
            default => max(0, $seconds).'s',
        };
    }

    private function key(RouterConnection $connection): string
    {
        return 'network:health:'.$connection->account_id.':'.$connection->id.':'.md5((string) $connection->tunnel_public_key);
    }

    private function number(mixed $value): ?int
    {
        return is_numeric($value) && $value >= 0 ? (int) $value : null;
    }
}
