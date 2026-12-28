<?php

namespace App\Jobs\Radius;

use App\Contracts\AuditLogger;
use App\Contracts\SessionController;
use App\Enums\AuditSource;
use App\Models\NetworkSession;
use App\Models\Subscriber;
use App\Services\Sessions\SessionDisconnectException;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Ends the sessions that were open when a subscriber's fair-use state changed,
 * so the next login gets the matching treatment. Sessions opened later are left alone.
 */
class FairUseDisconnect implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const LIMIT_REACHED = 'limit_reached';

    public const LIFTED = 'lifted';

    public int $tries = 4;

    public int $timeout = 80;

    /** @param  list<int>  $sessionIds */
    public function __construct(
        public readonly int $accountId,
        public readonly int $subscriberId,
        public readonly array $sessionIds,
        public readonly string $reason = self::LIMIT_REACHED,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    /** Queue a disconnect of the subscriber's currently open sessions after commit. */
    public static function dispatchFor(Subscriber $subscriber, string $reason = self::LIMIT_REACHED): void
    {
        if ($subscriber->trashed() || ! app()->bound(SessionController::class)) {
            return;
        }

        $accountId = (int) $subscriber->account_id;
        $ids = NetworkSession::query()
            ->where('account_id', $accountId)
            ->where('subscriber_id', $subscriber->getKey())
            ->online()
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($ids !== []) {
            self::dispatch($accountId, (int) $subscriber->getKey(), $ids, $reason)->afterCommit();
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(TenantContext $tenant, Container $container, AuditLogger $audit): void
    {
        if (! $container->bound(SessionController::class)) {
            return;
        }

        $tenant->runAs($this->accountId, function () use ($container, $audit): void {
            $subscriber = Subscriber::query()
                ->where('account_id', $this->accountId)
                ->with('package')
                ->find($this->subscriberId);

            if ($subscriber === null) {
                return;
            }

            $package = $subscriber->package;
            $action = $package?->fairUseAt((int) $subscriber->data_used_bytes);

            if ($this->reason === self::LIMIT_REACHED && $action === null) {
                return;
            }

            $sessions = NetworkSession::query()
                ->where('account_id', $this->accountId)
                ->where('subscriber_id', $this->subscriberId)
                ->whereKey($this->sessionIds)
                ->online()
                ->orderBy('id')
                ->get();

            if ($sessions->isEmpty()) {
                return;
            }

            $controller = $container->make(SessionController::class);
            $failure = null;

            foreach ($sessions as $session) {
                try {
                    $controller->disconnect($session);
                } catch (SessionDisconnectException $exception) {
                    $failure ??= $exception;
                }
            }

            if ($failure !== null) {
                if ($this->job !== null && $this->attempts() < $this->tries && $this->job->getConnectionName() !== 'sync') {
                    $this->release($this->backoff()[$this->attempts() - 1] ?? 60);

                    return;
                }

                Log::warning('Could not disconnect sessions for fair use.', [
                    'account_id' => $this->accountId,
                    'subscriber_id' => $this->subscriberId,
                    'reason' => $this->reason,
                    'error' => $failure->getMessage(),
                ]);

                return;
            }

            $audit->record('radius.fair_use_disconnect', $subscriber, context: [
                'reason' => $this->reason,
                'action' => $action,
                'sessions' => $sessions->count(),
                'data_used_bytes' => (int) $subscriber->data_used_bytes,
                'fup_limit_bytes' => $package?->fup_limit_bytes,
            ], source: AuditSource::System);
        });
    }
}
