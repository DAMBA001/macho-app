<?php

namespace App\Services\Messaging;

use App\Contracts\Messenger;
use App\Enums\MessageEvent;
use App\Models\Message;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Closure;
use Throwable;

/** Runs automatic notifications for one account without breaking the caller. */
class EventNotifier
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Messenger $messenger,
        private readonly SmsProvider $provider,
        private readonly MessageTemplates $templates,
    ) {}

    public function run(int $accountId, MessageEvent $event, Closure $callback): void
    {
        try {
            $this->tenant->runAs($accountId, function () use ($event, $callback): void {
                if (! $this->provider->available() || ! $this->templates->isEnabled($event)) {
                    return;
                }

                $callback($this);
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @param  array<string, scalar|null>  $variables */
    public function send(Subscriber $subscriber, MessageEvent $event, string $dedupeKey, array $variables = []): ?Message
    {
        return $this->messenger->notify($subscriber, $event, $variables, $dedupeKey);
    }
}
