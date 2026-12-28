<?php

namespace App\Jobs\Imports;

use App\Services\Imports\SubscriberImporter;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class RunSubscriberImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $backoff = 10;

    public function __construct(public readonly int $accountId, public readonly int $importId)
    {
        $this->onQueue(config('billing.queues.default', 'default'));
    }

    public function handle(TenantContext $tenant, SubscriberImporter $importer): void
    {
        $sync = $this->job === null || $this->job->getConnectionName() === 'sync';

        do {
            $more = $tenant->runAs($this->accountId, fn () => $importer->runChunk($this->importId));
        } while ($more && $sync);

        if ($more) {
            self::dispatch($this->accountId, $this->importId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->runAs(
            $this->accountId,
            fn () => app(SubscriberImporter::class)->abort($this->importId, 'The import stopped because of an unexpected error.'),
        );
    }
}
