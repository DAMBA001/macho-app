<?php

namespace App\Services\Network;

use App\Enums\RouterConnectionStatus;
use App\Jobs\Network\SendRouterAlert;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\RouterStatusEvent;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps each router's online and offline history and decides which changes
 * deserve an alert.
 */
class RouterStatusHistory
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly RouterAlertSettings $settings,
    ) {}

    public function record(int $routerId, RouterConnectionStatus $status): ?RouterStatusEvent
    {
        $account = $this->tenant->account();
        $hasRecipients = $this->settings->recipients($account) !== [];

        $event = DB::transaction(function () use ($account, $routerId, $status, $hasRecipients): ?RouterStatusEvent {
            $router = MikrotikDevice::query()->where('account_id', $account->id)->lockForUpdate()->find($routerId);

            if ($router === null) {
                return null;
            }

            $connection = RouterConnection::query()->where('mikrotik_device_id', $router->id)->first();
            $setup = $connection === null ? null : RouterOperations::setupKey($connection);
            $previous = $this->latest($router->id);

            if ($previous !== null && $previous->status === $status && $previous->setup_key === $setup) {
                return null;
            }

            $alert = RouterStatusEvent::ALERT_NONE;

            if ($hasRecipients && $status === RouterConnectionStatus::Offline) {
                $alert = $this->coolingDown($router->id) ? RouterStatusEvent::ALERT_SUPPRESSED : RouterStatusEvent::ALERT_QUEUED;
            }

            // Only a recovery from an alerted outage of the same setup is announced.
            if ($status === RouterConnectionStatus::Online
                && $previous?->status === RouterConnectionStatus::Offline
                && $previous->setup_key === $setup
                && in_array($previous->alert_status, [RouterStatusEvent::ALERT_QUEUED, RouterStatusEvent::ALERT_SENT], true)) {
                $alert = RouterStatusEvent::ALERT_QUEUED;
            }

            return RouterStatusEvent::query()->create([
                'account_id' => $account->id,
                'mikrotik_device_id' => $router->id,
                'status' => $status,
                'setup_key' => $setup,
                'reason' => $status === RouterConnectionStatus::Offline ? $connection?->last_error : null,
                'alert_status' => $alert,
                'alerted_at' => $alert === RouterStatusEvent::ALERT_QUEUED ? now() : null,
                'occurred_at' => now(),
            ]);
        });

        if ($event?->alert_status === RouterStatusEvent::ALERT_QUEUED) {
            SendRouterAlert::dispatch((int) $event->account_id, (int) $event->id)->afterCommit();
        }

        return $event;
    }

    /**
     * Announce an outage that was held back by the cooldown and is still going on.
     */
    public function releaseSuppressed(RouterConnection $connection): void
    {
        if ($connection->status !== RouterConnectionStatus::Offline) {
            return;
        }

        $latest = $this->latest((int) $connection->mikrotik_device_id);

        if ($latest?->alert_status !== RouterStatusEvent::ALERT_SUPPRESSED
            || $latest->setup_key !== RouterOperations::setupKey($connection)
            || $this->coolingDown((int) $connection->mikrotik_device_id)) {
            return;
        }

        $event = DB::transaction(function () use ($connection, $latest): ?RouterStatusEvent {
            MikrotikDevice::query()->whereKey($connection->mikrotik_device_id)->lockForUpdate()->first();
            $current = $this->latest((int) $connection->mikrotik_device_id);

            if ($current?->id !== $latest->id || $current->alert_status !== RouterStatusEvent::ALERT_SUPPRESSED) {
                return null;
            }

            $current->update(['alert_status' => RouterStatusEvent::ALERT_QUEUED, 'alerted_at' => now()]);

            return $current;
        });

        if ($event !== null) {
            SendRouterAlert::dispatch((int) $event->account_id, (int) $event->id)->afterCommit();
        }
    }

    /**
     * Recent changes, newest first, each with how long that state lasted.
     *
     * @return Collection<int, array{event: RouterStatusEvent, seconds: int, current: bool, ended: bool}>
     */
    public function recent(MikrotikDevice $router): Collection
    {
        $events = RouterStatusEvent::query()
            ->where('mikrotik_device_id', $router->id)
            ->latest('id')
            ->limit(max(1, (int) config('network.history.limit', 20)))
            ->get();

        $connection = $router->routerConnection;
        $setup = $connection === null ? null : RouterOperations::setupKey($connection);

        return $events->values()->map(function (RouterStatusEvent $event, int $index) use ($events, $connection, $setup): array {
            $next = $index > 0 ? $events[$index - 1] : null;
            $current = $next === null && $connection !== null && $event->setup_key === $setup && $connection->status === $event->status;
            $end = $next?->occurred_at ?? ($current ? now() : $event->occurred_at);

            return [
                'event' => $event,
                'seconds' => max(0, $end->getTimestamp() - $event->occurred_at->getTimestamp()),
                'current' => $current,
                'ended' => $next !== null && $next->setup_key === $event->setup_key,
            ];
        });
    }

    public static function prune(TenantContext $tenant): int
    {
        $days = max(1, (int) config('network.history.retention_days', 180));

        return $tenant->acrossAccounts(function () use ($days): int {
            // Keep the newest event of every router so the next change is judged correctly.
            $keep = RouterStatusEvent::query()->selectRaw('max(id)')->groupBy('mikrotik_device_id');

            return RouterStatusEvent::query()
                ->where('occurred_at', '<', now()->subDays($days))
                ->whereNotIn('id', $keep)
                ->delete();
        });
    }

    private function latest(int $routerId): ?RouterStatusEvent
    {
        return RouterStatusEvent::query()->where('mikrotik_device_id', $routerId)->latest('id')->first();
    }

    private function coolingDown(int $routerId): bool
    {
        $minutes = max(0, (int) config('network.alerts.cooldown_minutes', 15));

        if ($minutes === 0) {
            return false;
        }

        return RouterStatusEvent::query()
            ->where('mikrotik_device_id', $routerId)
            ->where('status', RouterConnectionStatus::Offline->value)
            ->whereNotNull('alerted_at')
            ->where('alerted_at', '>', now()->subMinutes($minutes))
            ->exists();
    }
}
