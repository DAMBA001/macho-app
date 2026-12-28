<?php

namespace App\Jobs\Vouchers;

use App\Services\Vouchers\VoucherInventory;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ExpireVouchers implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.default', 'default'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, VoucherInventory $inventory): void
    {
        $tenant->runAs($this->accountId, fn () => $inventory->expireDue());
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        foreach (VoucherInventory::accountsDue($tenant) as $accountId) {
            self::dispatch($accountId);
        }
    }
}
