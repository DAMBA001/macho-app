<?php

namespace App\Listeners\Messaging;

use App\Enums\MessageEvent;
use App\Events\SubscriberExpired;
use App\Models\Subscriber;
use App\Services\Messaging\EventNotifier;

class SendExpiredMessage
{
    public function __construct(private readonly EventNotifier $notifier) {}

    public function notify(SubscriberExpired $event): void
    {
        $subscriberId = $event->subscriber->getKey();

        $this->notifier->run((int) $event->subscriber->account_id, MessageEvent::Expired, function (EventNotifier $notifier) use ($subscriberId): void {
            $subscriber = Subscriber::query()->find($subscriberId);

            if ($subscriber === null || ! $subscriber->isExpired()) {
                return;
            }

            $ended = $subscriber->accessEndsAt()->getTimestamp();

            $notifier->send($subscriber, MessageEvent::Expired, "expired:{$subscriber->getKey()}:{$ended}");
        });
    }
}
