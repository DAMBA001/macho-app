<?php

namespace App\Jobs\Subscribers;

use App\Contracts\AuditLogger;
use App\Contracts\RouterClient;
use App\Enums\AuditSource;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Services\Network\NetworkException;
use App\Services\Subscribers\BindingException;
use App\Services\Subscribers\BindingManager;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncRouterBinding implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    public int $timeout = 80;

    public function __construct(
        public readonly int $accountId,
        public readonly int $operationId,
    ) {
        $this->tries = max(1, (int) config('subscribers.bindings.attempts', 3));
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function handle(TenantContext $tenant, BindingManager $bindings, AuditLogger $audit): void
    {
        $tenant->runAs($this->accountId, function () use ($bindings, $audit): void {
            $operation = RouterOperation::query()->where('account_id', $this->accountId)->find($this->operationId);

            if ($operation === null || $operation->status !== RouterOperationStatus::Queued) {
                return;
            }

            $lock = Cache::lock('subscribers:binding:'.$operation->mikrotik_device_id, $this->timeout + 10);

            if (! $lock->get()) {
                if ($this->canRetry()) {
                    $this->release(5);

                    return;
                }

                RouterOperation::query()
                    ->whereKey($operation->id)
                    ->where('status', RouterOperationStatus::Queued->value)
                    ->update([
                        'status' => RouterOperationStatus::Failed->value,
                        'error' => 'Another binding update on this router was still running.',
                        'finished_at' => now(),
                        'updated_at' => now(),
                    ]);

                return;
            }

            try {
                $claimed = RouterOperation::query()
                    ->whereKey($operation->id)
                    ->where('status', RouterOperationStatus::Queued->value)
                    ->update([
                        'status' => RouterOperationStatus::Running->value,
                        'attempts' => $operation->attempts + 1,
                        'started_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($claimed !== 1) {
                    return;
                }

                $operation->refresh();
                $this->run($operation, $bindings, $audit);
            } finally {
                $lock->release();
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->runAs($this->accountId, function (): void {
            RouterOperation::query()
                ->whereKey($this->operationId)
                ->whereIn('status', [RouterOperationStatus::Queued->value, RouterOperationStatus::Running->value])
                ->update([
                    'status' => RouterOperationStatus::Failed->value,
                    'error' => 'The binding update did not finish.',
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }

    private function run(RouterOperation $operation, BindingManager $bindings, AuditLogger $audit): void
    {
        $connection = RouterConnection::query()
            ->where('account_id', $this->accountId)
            ->where('mikrotik_device_id', $operation->mikrotik_device_id)
            ->first();

        $context = [
            'operation_id' => $operation->id,
            'operation' => $operation->operation,
            'subscriber_id' => $operation->payload['subscriber_id'] ?? null,
        ];

        try {
            if ($connection === null) {
                throw new BindingException('The router connection was released.');
            }

            if ($connection->mode !== RouterMode::Managed) {
                throw new BindingException('The router is in read-only mode.');
            }

            $steps = $bindings->apply($operation, $connection, app(RouterClient::class));

            $operation->update([
                'status' => RouterOperationStatus::Succeeded,
                'result' => ['steps' => $steps],
                'error' => null,
                'finished_at' => now(),
            ]);

            $audit->record('subscriber.binding_synced', $operation, context: $context + ['steps' => $steps], source: AuditSource::System);
        } catch (Throwable $exception) {
            $known = $exception instanceof BindingException || $exception instanceof NetworkException;

            if (! $known) {
                report($exception);
            }

            $error = $known ? $exception->getMessage() : 'The binding update failed unexpectedly.';

            if ($exception instanceof NetworkException && $this->canRetry()) {
                $operation->update(['status' => RouterOperationStatus::Queued, 'error' => $error]);
                $this->release(max(1, (int) config('subscribers.bindings.retry_seconds', 30)) * $this->attempts());

                return;
            }

            $operation->update([
                'status' => RouterOperationStatus::Failed,
                'error' => $error,
                'finished_at' => now(),
            ]);

            $audit->record('subscriber.binding_failed', $operation, context: $context + ['error' => $error], source: AuditSource::System);
        }
    }

    private function canRetry(): bool
    {
        return $this->job !== null
            && $this->job->getConnectionName() !== 'sync'
            && $this->attempts() < $this->tries;
    }
}
