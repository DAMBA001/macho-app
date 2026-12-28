<?php

namespace App\Jobs\Network;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterServiceTemplates;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class ConfigureRouterServices implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(
        public readonly int $accountId,
        public readonly int $operationId,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function handle(TenantContext $tenant, RouterServiceTemplates $templates, AuditLogger $audit): void
    {
        $tenant->runAs($this->accountId, function () use ($templates, $audit): void {
            $claimed = RouterOperation::query()
                ->whereKey($this->operationId)
                ->where('account_id', $this->accountId)
                ->where('status', RouterOperationStatus::Queued->value)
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
            $connection = RouterConnection::query()->where('mikrotik_device_id', $operation->mikrotik_device_id)->first();

            try {
                if ($connection === null) {
                    throw new NetworkException('The router connection was released.');
                }

                if ($connection->mode !== RouterMode::Managed) {
                    throw new NetworkException('The router is in read-only mode.');
                }

                $payload = $templates->validate(
                    (array) ($operation->payload['services'] ?? []),
                    (array) ($operation->payload['ports'] ?? []),
                    $operation->payload['subnet'] ?? null,
                );

                $steps = $templates->apply($connection, $payload['services'], $payload['ports'], $payload['subnet']);

                $connection->update([
                    'pppoe_enabled' => $connection->pppoe_enabled || in_array('pppoe', $payload['services'], true),
                    'hotspot_enabled' => $connection->hotspot_enabled || in_array('hotspot', $payload['services'], true),
                    'service_ports' => array_values(array_unique([...($connection->service_ports ?? []), ...$payload['ports']])),
                    'service_subnet' => $payload['subnet'],
                ]);

                $operation->update([
                    'status' => RouterOperationStatus::Succeeded,
                    'result' => ['steps' => $steps],
                    'finished_at' => now(),
                ]);

                $audit->record('router.services_configured', $connection, new: $payload, context: ['operation_id' => $operation->id], source: AuditSource::System);
            } catch (Throwable $exception) {
                if (! $exception instanceof NetworkException) {
                    report($exception);
                }

                $operation->update([
                    'status' => RouterOperationStatus::Failed,
                    'error' => $exception instanceof NetworkException ? $exception->getMessage() : 'The service configuration failed unexpectedly.',
                    'finished_at' => now(),
                ]);

                $audit->record('router.services_failed', $connection ?? $operation, context: ['operation_id' => $operation->id, 'error' => $operation->error], source: AuditSource::System);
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
                    'error' => 'The service configuration did not finish.',
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }
}
