<?php

namespace App\Services\Developer;

use App\Jobs\Developer\DeliverWebhook;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\PlanLimitService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class WebhookDispatcher
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PlanLimitService $plans,
    ) {}

    /**
     * Queue one delivery for each active webhook listening to the event.
     * The same key is delivered once per webhook.
     *
     * @param  Closure(): ?array<string, mixed>  $data
     */
    public function dispatch(string $event, string $key, Closure $data): void
    {
        $webhooks = Webhook::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (Webhook $webhook) => $webhook->listensTo($event));

        if ($webhooks->isEmpty() || ! $this->plans->hasAccess($this->tenant->account())) {
            return;
        }

        $payload = $data();

        if ($payload === null) {
            return;
        }

        $eventId = self::eventId($this->tenant->require().":{$event}:{$key}");

        foreach ($webhooks as $webhook) {
            $this->queue($webhook, $event, $eventId, $payload);
        }
    }

    public function test(Webhook $webhook): WebhookDelivery
    {
        return $this->queue($webhook, WebhookEvents::TEST, (string) Str::uuid(), [
            'webhook_id' => (int) $webhook->id,
            'message' => 'This is a test event.',
        ]);
    }

    private static function eventId(string $seed): string
    {
        $bytes = substr(hash('sha256', 'macho-webhook:'.$seed, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @param  array<string, mixed>  $data */
    private function queue(Webhook $webhook, string $event, string $eventId, array $data): ?WebhookDelivery
    {
        try {
            $delivery = DB::transaction(fn () => WebhookDelivery::query()->create([
                'webhook_id' => $webhook->id,
                'event_id' => $eventId,
                'event' => $event,
                'payload' => [
                    'id' => $eventId,
                    'event' => $event,
                    'created_at' => ApiRecords::time(now()),
                    'data' => $data,
                ],
                'status' => WebhookDelivery::PENDING,
                'attempts' => 0,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        try {
            DeliverWebhook::dispatch((int) $delivery->account_id, (int) $delivery->id);
        } catch (Throwable $exception) {
            report($exception);
            WebhookDelivery::query()->whereKey($delivery->id)->where('status', WebhookDelivery::PENDING)->update([
                'status' => WebhookDelivery::FAILED,
                'error' => 'The delivery could not be queued.',
            ]);
        }

        return $delivery;
    }
}
