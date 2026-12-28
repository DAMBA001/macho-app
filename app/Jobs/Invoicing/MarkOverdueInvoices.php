<?php

namespace App\Jobs\Invoicing;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Services\Invoicing\InvoiceManager;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class MarkOverdueInvoices implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 800;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.payments', 'payments'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, InvoiceManager $invoices): void
    {
        $tenant->runAs($this->accountId, fn () => $invoices->markOverdue());
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        $accounts = $tenant->acrossAccounts(fn () => Invoice::query()
            ->whereIn('status', [InvoiceStatus::Pending->value, InvoiceStatus::Partial->value])
            ->where('due_at', '<', now())
            ->distinct()
            ->pluck('account_id'));

        foreach ($accounts as $accountId) {
            self::dispatch((int) $accountId);
        }
    }
}
