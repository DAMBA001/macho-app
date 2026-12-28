<?php

namespace App\Jobs\Network;

use App\Models\MikrotikDevice;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * One queued scan of a router, run for that router's account.
 */
abstract class RouterScanJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    public int $maxExceptions = 1;

    public int $timeout = 80;

    public int $uniqueFor = 600;

    /** @var array<string, array|null> */
    private static array $inlineResults = [];

    public function __construct(
        public readonly int $accountId,
        public readonly int $deviceId,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public static function forDevice(MikrotikDevice $device): static
    {
        return new static((int) $device->account_id, (int) $device->getKey());
    }

    public static function runsInline(): bool
    {
        $connection = config('queue.default');

        return config("queue.connections.{$connection}.driver") === 'sync';
    }

    /**
     * Queue the scan. Returns its outcome when the queue runs inline.
     */
    public function enqueue(): ?array
    {
        $key = $this->resultKey();
        unset(self::$inlineResults[$key]);

        dispatch($this);

        $result = self::$inlineResults[$key] ?? null;
        unset(self::$inlineResults[$key]);

        return $result;
    }

    private function resultKey(): string
    {
        return static::class.':'.$this->deviceId;
    }

    public function uniqueId(): string
    {
        return (string) $this->deviceId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('router-scan:'.$this->deviceId))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(120),
        ];
    }

    public function handle(TenantContext $tenant): ?array
    {
        $result = $tenant->runAs($this->accountId, function (): ?array {
            $device = MikrotikDevice::query()
                ->where('account_id', $this->accountId)
                ->find($this->deviceId);

            return $device === null ? null : $this->scan($device);
        });

        if (self::runsInline()) {
            self::$inlineResults[$this->resultKey()] = $result;
        }

        return $result;
    }

    abstract protected function scan(MikrotikDevice $device): ?array;
}
