<?php

namespace App\Jobs\Imports;

use App\Services\Imports\SubscriberImporter;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class PruneSubscriberImports implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.default', 'default'));
    }

    public function handle(TenantContext $tenant, SubscriberImporter $importer): void
    {
        $tenant->runAs($this->accountId, fn () => $importer->prune());
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        foreach (SubscriberImporter::accountsToPrune($tenant) as $accountId) {
            self::dispatch($accountId);
        }
    }
}
