<?php

namespace App\Jobs\Developer;

use App\Models\Account;
use App\Models\WebhookDelivery;
use App\Services\Developer\WebhookEvents;
use App\Services\Developer\WebhookSender;
use App\Services\PlanLimitService;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    public int $timeout = 60;

    public function __construct(
        public readonly int $accountId,
        public readonly int $deliveryId,
    ) {
        $this->tries = self::maxAttempts();
        $this->onQueue(config('billing.queues.default', 'default'));
        $this->afterCommit();
    }

    public static function maxAttempts(): int
    {
        return max(1, min(20, (int) config('developer.webhooks.attempts', 6)));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return array_values(array_map('intval', (array) config('developer.webhooks.backoff', [60]))) ?: [60];
    }

    public function handle(TenantContext $tenant, WebhookSender $sender, PlanLimitService $plans): void
    {
        $lock = Cache::lock('developer:webhook-delivery:'.$this->deliveryId, $this->timeout + 30);

        if (! $lock->get()) {
            return;
        }

        try {
            $tenant->runAs($this->accountId, fn () => $this->deliver($sender, $plans));
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->runAs($this->accountId, function (): void {
            $delivery = WebhookDelivery::query()->where('account_id', $this->accountId)->find($this->deliveryId);

            if ($delivery?->isOpen()) {
                $delivery->update([
                    'status' => WebhookDelivery::FAILED,
                    'error' => $delivery->error ?? 'The delivery could not be completed.',
                ]);
            }
        });
    }

    private function deliver(WebhookSender $sender, PlanLimitService $plans): void
    {
        $delivery = WebhookDelivery::query()->with('webhook')->where('account_id', $this->accountId)->find($this->deliveryId);

        if ($delivery === null || ! $delivery->isOpen()) {
            return;
        }

        $webhook = $delivery->webhook;

        $cancel = match (true) {
            $webhook === null || ! $webhook->is_active => 'The webhook was paused.',
            $delivery->event !== WebhookEvents::TEST && ! $webhook->listensTo($delivery->event) => 'The webhook no longer receives this event.',
            ! $plans->hasAccess(Account::query()->find($this->accountId)) => 'The workspace has no active subscription.',
            default => null,
        };

        if ($cancel !== null) {
            $delivery->update(['status' => WebhookDelivery::CANCELLED, 'error' => $cancel]);

            return;
        }

        $delivery->update(['attempts' => $delivery->attempts + 1]);

        $result = $sender->send($webhook, $delivery);

        if ($result['error'] === null) {
            $delivery->update([
                'status' => WebhookDelivery::DELIVERED,
                'response_status' => $result['status'],
                'error' => null,
                'delivered_at' => now(),
            ]);

            return;
        }

        $retry = $result['retryable']
            && $delivery->attempts < $this->tries
            && $this->job !== null
            && $this->attempts() < $this->tries
            && $this->job->getConnectionName() !== 'sync';

        $updated = WebhookDelivery::query()
            ->whereKey($delivery->id)
            ->whereIn('status', [WebhookDelivery::PENDING, WebhookDelivery::RETRYING])
            ->update([
                'status' => $retry ? WebhookDelivery::RETRYING : WebhookDelivery::FAILED,
                'response_status' => $result['status'],
                'error' => Str::limit($result['error'], 250, ''),
            ]);

        if ($retry && $updated > 0) {
            $backoff = $this->backoff();
            $this->release($backoff[$delivery->attempts - 1] ?? end($backoff));
        }
    }
}
