<?php

namespace App\Jobs\Radius;

use App\Contracts\SessionAccounting;
use App\Models\NetworkSession;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class CloseStaleSessions implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function handle(TenantContext $tenant, SessionAccounting $accounting): void
    {
        $accounts = $tenant->acrossAccounts(fn () => NetworkSession::query()
            ->online()
            ->distinct()
            ->pluck('account_id'));

        foreach ($accounts as $accountId) {
            try {
                $tenant->runAs((int) $accountId, fn () => $accounting->closeStale());
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
