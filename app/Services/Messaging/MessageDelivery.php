<?php

namespace App\Services\Messaging;

use App\Data\DeliveryResult;
use App\Data\OutboundMessage;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Models\Integration;
use App\Models\Message;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class MessageDelivery
{
    public const TEST_PREFIX = 'test:';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SmsProvider $provider,
    ) {}

    public function deliver(int $messageId): void
    {
        $accountId = $this->tenant->require();
        $lock = Cache::lock("messaging:send:{$messageId}", 120);

        if (! $lock->get()) {
            return;
        }

        try {
            $message = Message::query()->where('account_id', $accountId)->find($messageId);

            if ($message === null || $message->status !== MessageStatus::Queued) {
                return;
            }

            $status = $this->provider->status();

            if ($status['provider'] === null) {
                $this->record($message, new DeliveryResult(MessageStatus::Failed, error: $status['reason']));

                return;
            }

            try {
                [$integration, $gateway] = $this->provider->resolve();
                $message->integration_id = $integration->getKey();
                $message->save();

                $result = $gateway->send($integration, new OutboundMessage(
                    channel: $message->channel,
                    recipient: $message->recipient,
                    body: $message->body,
                    subject: $message->subject,
                    subscriber: $message->subscriber,
                    event: $message->event === null ? null : MessageEvent::tryFrom($message->event),
                    dedupeKey: $message->dedupe_key,
                ));
            } catch (Throwable $exception) {
                report($exception);
                $result = new DeliveryResult(MessageStatus::Failed, error: 'The message could not be sent.');
            }

            $this->record($message, $result);
        } finally {
            $lock->release();
        }
    }

    public function fail(int $messageId, string $error): void
    {
        Message::query()
            ->where('account_id', $this->tenant->require())
            ->whereKey($messageId)
            ->where('status', MessageStatus::Queued->value)
            ->update(['status' => MessageStatus::Failed->value, 'error' => Str::limit($error, 250)]);
    }

    /** Apply a provider delivery report. Final states are kept. */
    public function report(Integration $integration, string $reference, MessageStatus $status, ?string $reason = null): bool
    {
        $accountId = $this->tenant->require();

        return DB::transaction(function () use ($accountId, $integration, $reference, $status, $reason): bool {
            $message = Message::query()
                ->where('account_id', $accountId)
                ->where('integration_id', $integration->getKey())
                ->where('provider_reference', $reference)
                ->lockForUpdate()
                ->first();

            if ($message === null) {
                return false;
            }

            if ($message->status !== MessageStatus::Sent || $status === MessageStatus::Sent) {
                return true;
            }

            if ($status === MessageStatus::Delivered) {
                $message->status = MessageStatus::Delivered;
                $message->delivered_at = now();
                $message->error = null;
            } elseif ($status === MessageStatus::Failed) {
                $message->status = MessageStatus::Failed;
                $message->error = Str::limit(filled($reason) ? (string) $reason : 'Delivery failed.', 250);
            }

            $message->save();

            return true;
        });
    }

    private function record(Message $message, DeliveryResult $result): void
    {
        $status = $result->status === MessageStatus::Queued ? MessageStatus::Sent : $result->status;

        $message->status = $status;
        $message->provider_reference = $result->providerReference === null ? null : Str::limit($result->providerReference, 128, '');
        $message->cost_minor = $result->costMinor;

        if ($status === MessageStatus::Failed) {
            $message->error = Str::limit($result->error ?? 'The message could not be sent.', 250);
        } else {
            $message->error = null;
            $message->sent_at = now();
            $message->delivered_at = $status === MessageStatus::Delivered ? now() : null;
        }

        $message->save();

        if ($status !== MessageStatus::Failed && $message->integration_id !== null
            && str_starts_with((string) $message->dedupe_key, self::TEST_PREFIX)) {
            Integration::query()->whereKey($message->integration_id)->update(['last_verified_at' => now()]);
        }
    }
}
