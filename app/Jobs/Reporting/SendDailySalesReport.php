<?php

namespace App\Jobs\Reporting;

use App\Models\Account;
use App\Services\Reporting\DailySalesReport;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendDailySalesReport implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.default', 'default'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, DailySalesReport $report): void
    {
        if (! Account::query()->whereKey($this->accountId)->exists()) {
            return;
        }

        $tenant->runAs($this->accountId, fn () => $report->sendDue());
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        $report = app(DailySalesReport::class);

        $due = $tenant->acrossAccounts(function () use ($report): array {
            $ids = [];

            Account::query()
                ->whereNotNull('settings')
                ->select(['id', 'timezone', 'settings'])
                ->chunkById(200, function ($accounts) use ($report, &$ids): void {
                    foreach ($accounts as $account) {
                        if ($report->dueDate($account) !== null) {
                            $ids[] = (int) $account->id;
                        }
                    }
                });

            return $ids;
        });

        foreach ($due as $accountId) {
            self::dispatch($accountId);
        }
    }
}
