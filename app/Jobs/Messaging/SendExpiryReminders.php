<?php

namespace App\Jobs\Messaging;

use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use App\Services\Messaging\ExpiryReminders;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendExpiryReminders implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.messaging', 'messaging'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, ExpiryReminders $reminders): void
    {
        $tenant->runAs($this->accountId, fn () => $reminders->sendDue());
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        $now = now();

        $accounts = $tenant->acrossAccounts(fn () => Subscriber::query()
            ->where('status', SubscriberStatus::Active->value)
            ->whereNotNull('phone')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->copy()->addHours((int) config('messaging.reminders.max_hours')))
            ->distinct()
            ->pluck('account_id'));

        foreach ($accounts as $accountId) {
            self::dispatch((int) $accountId);
        }
    }
}
