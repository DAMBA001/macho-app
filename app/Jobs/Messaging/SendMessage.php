<?php

namespace App\Jobs\Messaging;

use App\Services\Messaging\MessageDelivery;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class SendMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /* A retry after an unclear failure could send the same SMS twice. */
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $accountId,
        public readonly int $messageId,
    ) {
        $this->onQueue(config('billing.queues.messaging', 'messaging'));
        $this->afterCommit();
    }

    public function handle(TenantContext $tenant, MessageDelivery $delivery): void
    {
        $tenant->runAs($this->accountId, fn () => $delivery->deliver($this->messageId));
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->runAs(
            $this->accountId,
            fn () => app(MessageDelivery::class)->fail($this->messageId, 'The message could not be sent.'),
        );
    }
}
