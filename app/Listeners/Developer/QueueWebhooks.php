<?php

namespace App\Listeners\Developer;

use App\Events\PaymentConfirmed;
use App\Events\PaymentReversed;
use App\Events\SubscriberCreated;
use App\Events\SubscriberExpired;
use App\Events\SubscriberRenewed;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Services\Developer\ApiRecords;
use App\Services\Developer\WebhookDispatcher;
use App\Services\Developer\WebhookEvents;
use App\Tenancy\TenantContext;
use Closure;
use Throwable;

class QueueWebhooks
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WebhookDispatcher $dispatcher,
    ) {}

    public function paymentConfirmed(PaymentConfirmed $event): void
    {
        $this->payment(WebhookEvents::PAYMENT_CONFIRMED, $event->payment);
    }

    public function paymentReversed(PaymentReversed $event): void
    {
        $this->payment(WebhookEvents::PAYMENT_REVERSED, $event->payment);
    }

    public function subscriberCreated(SubscriberCreated $event): void
    {
        $this->subscriber(WebhookEvents::SUBSCRIBER_CREATED, $event->subscriber, (string) $event->subscriber->getKey());
    }

    public function subscriberExpired(SubscriberExpired $event): void
    {
        $subscriber = $event->subscriber;
        $ended = $subscriber->accessEndsAt()?->getTimestamp() ?? 0;

        $this->subscriber(WebhookEvents::SUBSCRIBER_EXPIRED, $subscriber, $subscriber->getKey().':'.$ended);
    }

    public function subscriberRenewed(SubscriberRenewed $event): void
    {
        $subscriberId = $event->subscriber->getKey();
        $extensionId = $event->extension->getKey();

        $this->run((int) $event->subscriber->account_id, WebhookEvents::SUBSCRIBER_RENEWED, (string) $extensionId, function () use ($subscriberId, $extensionId): ?array {
            $subscriber = Subscriber::withTrashed()->find($subscriberId);
            $extension = ServiceExtension::query()->where('subscriber_id', $subscriberId)->find($extensionId);

            if ($subscriber === null || $extension === null) {
                return null;
            }

            return ApiRecords::subscriber($subscriber) + ['extension' => ApiRecords::extension($extension)];
        });
    }

    private function payment(string $name, Payment $payment): void
    {
        $id = $payment->getKey();

        $this->run((int) $payment->account_id, $name, (string) $id, function () use ($id): ?array {
            $record = Payment::query()->find($id);

            return $record === null ? null : ApiRecords::payment($record);
        });
    }

    private function subscriber(string $name, Subscriber $subscriber, string $key): void
    {
        $id = $subscriber->getKey();

        $this->run((int) $subscriber->account_id, $name, $key, function () use ($id): ?array {
            $record = Subscriber::withTrashed()->find($id);

            return $record === null ? null : ApiRecords::subscriber($record);
        });
    }

    /** @param  Closure(): ?array<string, mixed>  $data */
    private function run(int $accountId, string $event, string $key, Closure $data): void
    {
        try {
            $this->tenant->runAs($accountId, fn () => $this->dispatcher->dispatch($event, $key, $data));
        } catch (Throwable $exception) {
            // A webhook problem must not interrupt the billing action that raised the event.
            report($exception);
        }
    }
}
