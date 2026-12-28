<?php

namespace App\Listeners\Subscribers;

use App\Enums\SubscriberType;
use App\Events\SubscriberExpired;
use App\Services\Subscribers\BindingManager;
use App\Tenancy\TenantContext;

class RemoveExpiredBinding
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly BindingManager $bindings,
    ) {}

    /** Named so Laravel's listener discovery does not register it a second time. */
    public function remove(SubscriberExpired $event): void
    {
        $subscriber = $event->subscriber;

        if ($subscriber->type !== SubscriberType::Binding) {
            return;
        }

        $this->tenant->runAs((int) $subscriber->account_id, fn () => $this->bindings->syncLocked((int) $subscriber->id));
    }
}
