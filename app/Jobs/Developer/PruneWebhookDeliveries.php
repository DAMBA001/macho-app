<?php

namespace App\Jobs\Developer;

use App\Models\WebhookDelivery;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class PruneWebhookDeliveries implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.default', 'default'));
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        $accounts = $tenant->acrossAccounts(fn () => WebhookDelivery::query()
            ->where('created_at', '<', self::cutoff())
            ->distinct()
            ->pluck('account_id'));

        foreach ($accounts as $accountId) {
            self::dispatch((int) $accountId);
        }
    }

    public function handle(TenantContext $tenant): void
    {
        $tenant->runAs($this->accountId, function (): void {
            WebhookDelivery::query()
                ->where('account_id', $this->accountId)
                ->where('created_at', '<', self::cutoff())
                ->delete();
        });
    }

    private static function cutoff(): CarbonInterface
    {
        return now()->subDays(max(1, (int) config('developer.webhooks.retention_days', 30)));
    }
}
