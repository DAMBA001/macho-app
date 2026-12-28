<?php

namespace App\Jobs\Sessions;

use App\Services\Sessions\SubscriberExpiry;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ExpireSubscribers implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, SubscriberExpiry $expiry): void
    {
        $tenant->runAs($this->accountId, fn () => $expiry->run());
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        foreach (SubscriberExpiry::accountsDue($tenant) as $accountId) {
            self::dispatch($accountId);
        }
    }
}
