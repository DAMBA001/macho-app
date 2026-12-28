<?php

namespace App\Jobs\Sessions;

use App\Models\NetworkSession;
use App\Models\Subscriber;
use App\Services\Sessions\RadiusSessionController;
use App\Services\Sessions\SessionDisconnectException;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class DisconnectSubscriberSessions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 80;

    /** @param  list<int>  $sessionIds */
    public function __construct(
        public readonly int $accountId,
        public readonly int $subscriberId,
        public readonly array $sessionIds,
        public readonly string $reason,
        public readonly bool $onlyIfNoAccess = false,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(TenantContext $tenant, RadiusSessionController $controller): void
    {
        $tenant->runAs($this->accountId, function () use ($controller): void {
            $subscriber = Subscriber::withTrashed()->where('account_id', $this->accountId)->find($this->subscriberId);

            if ($subscriber === null || ($this->onlyIfNoAccess && $subscriber->hasAccess())) {
                return;
            }

            $sessions = NetworkSession::query()
                ->where('account_id', $this->accountId)
                ->where('subscriber_id', $this->subscriberId)
                ->whereKey($this->sessionIds)
                ->online()
                ->orderBy('id')
                ->get();

            try {
                $controller->endAll($sessions, $this->reason);
            } catch (SessionDisconnectException $exception) {
                if ($this->job !== null && $this->attempts() < $this->tries && $this->job->getConnectionName() !== 'sync') {
                    $this->release($this->backoff()[$this->attempts() - 1] ?? 60);

                    return;
                }

                Log::warning('Could not disconnect subscriber sessions.', [
                    'account_id' => $this->accountId,
                    'subscriber_id' => $this->subscriberId,
                    'reason' => $this->reason,
                    'error' => $exception->getMessage(),
                ]);
            }
        });
    }
}
