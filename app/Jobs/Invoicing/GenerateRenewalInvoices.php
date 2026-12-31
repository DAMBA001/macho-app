<?php

namespace App\Jobs\Invoicing;

use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Models\Subscriber;
use App\Services\Invoicing\RecurringInvoices;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class GenerateRenewalInvoices implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 3000;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.payments', 'payments'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, RecurringInvoices $recurring): void
    {
        $tenant->runAs($this->accountId, fn () => $recurring->generate());
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        $now = now();

        $accounts = $tenant->acrossAccounts(fn () => Subscriber::query()
            ->where('type', SubscriberType::Pppoe->value)
            ->where('status', SubscriberStatus::Active->value)
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->copy()->addDays((int) config('invoicing.max_lead_days')))
            ->distinct()
            ->pluck('account_id'));

        foreach ($accounts as $accountId) {
            self::dispatch((int) $accountId);
        }
    }
}
