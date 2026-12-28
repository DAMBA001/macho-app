<?php

namespace App\Listeners\Sessions;

use App\Events\SubscriberAccessChanged;
use App\Jobs\Sessions\DisconnectSubscriberSessions;
use App\Services\Sessions\AccessChange;
use App\Tenancy\TenantContext;
use Throwable;

class DisconnectOnAccessChange
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AccessChange $changes,
    ) {}

    public function onAccessChanged(SubscriberAccessChanged $event): void
    {
        $subscriber = $event->subscriber;
        $accountId = (int) $subscriber->account_id;

        try {
            $this->tenant->runAs($accountId, function () use ($subscriber, $accountId): void {
                $change = $this->changes->evaluate($subscriber);

                if ($change === null) {
                    return;
                }

                DisconnectSubscriberSessions::dispatch(
                    $accountId,
                    (int) $subscriber->getKey(),
                    $change['session_ids'],
                    $change['reason'],
                    $change['only_if_no_access'],
                );
            });
        } catch (Throwable $exception) {
            // The subscriber change is already saved; the expiry job retries lost access.
            report($exception);
        }
    }
}
