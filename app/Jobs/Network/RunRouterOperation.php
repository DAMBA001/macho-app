<?php

namespace App\Jobs\Network;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Enums\RouterOperationStatus;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterOperations;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Runs one router operation at most once. A failed or interrupted run is
 * never retried, so a reboot cannot be sent twice.
 */
class RunRouterOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 80;

    public function __construct(
        public readonly int $accountId,
        public readonly int $operationId,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function handle(TenantContext $tenant, RouterOperations $operations, AuditLogger $audit): void
    {
        $tenant->runAs($this->accountId, function () use ($operations, $audit): void {
            $claimed = RouterOperation::query()
                ->whereKey($this->operationId)
                ->where('account_id', $this->accountId)
                ->whereIn('operation', RouterOperations::KINDS)
                ->where('status', RouterOperationStatus::Queued->value)
                ->where('attempts', 0)
                ->update([
                    'status' => RouterOperationStatus::Running->value,
                    'attempts' => 1,
                    'started_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                return;
            }

            $operation = RouterOperation::query()->findOrFail($this->operationId);
            $connection = RouterConnection::query()
                ->where('account_id', $this->accountId)
                ->where('mikrotik_device_id', $operation->mikrotik_device_id)
                ->first();

            try {
                if ($connection === null) {
                    throw new NetworkException('The router connection was released.');
                }

                $result = $operations->perform($operation, $connection);
            } catch (Throwable $exception) {
                if (! $exception instanceof NetworkException) {
                    report($exception);
                }

                $operation->update([
                    'status' => RouterOperationStatus::Failed,
                    'error' => $exception instanceof NetworkException ? $exception->getMessage() : 'The router operation failed unexpectedly.',
                    'finished_at' => now(),
                ]);

                $audit->record("router.{$operation->operation}_failed", $connection ?? $operation, context: ['operation_id' => $operation->id, 'error' => $operation->error], source: AuditSource::System);

                return;
            }

            $operation->update([
                'status' => RouterOperationStatus::Succeeded,
                'result' => $result,
                'finished_at' => now(),
            ]);

            $audit->record("router.{$operation->operation}_succeeded", $connection, context: ['operation_id' => $operation->id] + array_diff_key($result, ['steps' => true]), source: AuditSource::System);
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
                    'error' => 'The router operation did not finish. It was not retried.',
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }
}
