<?php

namespace App\Jobs\Radius;

use App\Contracts\SessionController;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * RouterOS applies Mikrotik-Total-Limit only to Hotspot, so a subscriber
 * who uses up a data cap is disconnected here as well.
 */
class DisconnectExhaustedSubscriber implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $accountId,
        public readonly int $subscriberId,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function uniqueId(): string
    {
        return (string) $this->subscriberId;
    }

    public function handle(TenantContext $tenant, Container $container): void
    {
        if (! $container->bound(SessionController::class)) {
            return;
        }

        $tenant->runAs($this->accountId, function () use ($container): void {
            $subscriber = Subscriber::query()
                ->where('account_id', $this->accountId)
                ->with('package')
                ->find($this->subscriberId);

            $cap = $subscriber?->package?->data_cap_bytes;

            if ($cap !== null && (int) $subscriber->data_used_bytes >= $cap) {
                $container->make(SessionController::class)->disconnectSubscriber($subscriber);
            }
        });
    }
}
