<?php

namespace App\Services\Subscribers;

use App\Contracts\AuditLogger;
use App\Contracts\RouterClient;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Enums\SubscriberType;
use App\Jobs\Subscribers\SyncRouterBinding;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Keeps a binding subscriber's RouterOS IP binding in step with its access.
 * A bypassed binding skips RADIUS, so it is only present while the subscriber has access.
 */
class BindingManager
{
    public const PUSH = 'push_binding';

    public const REMOVE = 'remove_binding';

    private const MENU = '/ip/hotspot/ip-binding';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function connection(int $routerId): ?RouterConnection
    {
        return RouterConnection::query()
            ->where('account_id', $this->tenant->require())
            ->where('mikrotik_device_id', $routerId)
            ->first();
    }

    public function isManaged(?RouterConnection $connection): bool
    {
        return $connection !== null
            && $connection->mode === RouterMode::Managed
            && filled($connection->tunnel_ip)
            && filled($connection->api_username)
            && filled($connection->api_password);
    }

    /** @return list<int> */
    public function managedRouterIds(): array
    {
        return RouterConnection::query()
            ->where('account_id', $this->tenant->require())
            ->where('mode', RouterMode::Managed->value)
            ->get()
            ->filter(fn (RouterConnection $connection) => $this->isManaged($connection))
            ->map(fn (RouterConnection $connection) => (int) $connection->mikrotik_device_id)
            ->values()
            ->all();
    }

    public function shouldBeBound(Subscriber $subscriber, ?int $routerId = null): bool
    {
        return $subscriber->type === SubscriberType::Binding
            && $subscriber->mikrotik_device_id !== null
            && ($routerId === null || (int) $subscriber->mikrotik_device_id === $routerId)
            && ($subscriber->mac_address !== null || $subscriber->static_ip !== null)
            && $subscriber->hasAccess();
    }

    /**
     * Queue whatever the subscriber's routers need to match its current state.
     * Call while holding the subscriber's row lock.
     *
     * @return list<RouterOperation>
     */
    public function sync(Subscriber $subscriber, bool $force = false): array
    {
        $latest = $this->operations($subscriber)
            ->orderByDesc('id')
            ->get()
            ->unique('mikrotik_device_id')
            ->keyBy(fn (RouterOperation $operation) => (int) $operation->mikrotik_device_id);

        $target = $this->shouldBeBound($subscriber) ? (int) $subscriber->mikrotik_device_id : null;
        $queued = [];

        foreach ($latest as $routerId => $operation) {
            if ($routerId === $target) {
                continue;
            }

            $retry = $force && $operation->status === RouterOperationStatus::Failed;

            if ($operation->operation === self::PUSH || $retry) {
                $queued[] = $this->queue($subscriber, $routerId, self::REMOVE, [
                    'mac_address' => $operation->payload['mac_address'] ?? null,
                    'ip_address' => $operation->payload['ip_address'] ?? null,
                ]);
            }
        }

        if ($target !== null) {
            $operation = $latest->get($target);
            $wanted = ['mac_address' => $subscriber->mac_address, 'ip_address' => $subscriber->static_ip];

            $current = $operation !== null
                && $operation->operation === self::PUSH
                && ($operation->payload['mac_address'] ?? null) === $wanted['mac_address']
                && ($operation->payload['ip_address'] ?? null) === $wanted['ip_address'];

            if ($force || ! $current) {
                $queued[] = $this->queue($subscriber, $target, self::PUSH, $wanted);
            }
        } elseif ($force && $queued === [] && $subscriber->type === SubscriberType::Binding && $subscriber->mikrotik_device_id !== null) {
            $queued[] = $this->queue($subscriber, (int) $subscriber->mikrotik_device_id, self::REMOVE, [
                'mac_address' => $subscriber->mac_address,
                'ip_address' => $subscriber->static_ip,
            ]);
        }

        return $queued;
    }

    /** @return list<RouterOperation> */
    public function syncLocked(int $subscriberId, bool $force = false): array
    {
        $accountId = $this->tenant->require();

        return DB::transaction(function () use ($accountId, $subscriberId, $force) {
            $subscriber = Subscriber::withTrashed()
                ->where('account_id', $accountId)
                ->whereKey($subscriberId)
                ->lockForUpdate()
                ->first();

            return $subscriber === null ? [] : $this->sync($subscriber, $force);
        });
    }

    /** @return Collection<int, RouterOperation> */
    public function recent(Subscriber $subscriber): Collection
    {
        return $this->operations($subscriber)
            ->with('router')
            ->latest('id')
            ->limit((int) config('subscribers.bindings.recent_operations', 5))
            ->get();
    }

    public function reconcileAll(): int
    {
        $count = 0;

        $this->tenant->acrossAccounts(function () use (&$count) {
            Subscriber::query()
                ->where('type', SubscriberType::Binding->value)
                ->whereNotNull('mikrotik_device_id')
                ->chunkById(200, function ($subscribers) use (&$count) {
                    foreach ($subscribers as $subscriber) {
                        try {
                            $count += $this->tenant->runAs((int) $subscriber->account_id, fn () => $this->isSettled($subscriber)
                                ? 0
                                : count($this->syncLocked((int) $subscriber->id)));
                        } catch (Throwable $e) {
                            report($e);
                        }
                    }
                });
        });

        return $count;
    }

    /** Whether the latest request on the subscriber's router already matches its state. */
    private function isSettled(Subscriber $subscriber): bool
    {
        $latest = $this->operations($subscriber)
            ->where('mikrotik_device_id', $subscriber->mikrotik_device_id)
            ->latest('id')
            ->first();

        if (! $this->shouldBeBound($subscriber)) {
            return $latest === null || $latest->operation === self::REMOVE;
        }

        return $latest !== null
            && $latest->operation === self::PUSH
            && ($latest->payload['mac_address'] ?? null) === $subscriber->mac_address
            && ($latest->payload['ip_address'] ?? null) === $subscriber->static_ip;
    }

    /**
     * Bring one router in line with the subscriber's current state.
     *
     * @return list<string>
     */
    public function apply(RouterOperation $operation, RouterConnection $connection, RouterClient $client): array
    {
        $subscriberId = (int) ($operation->payload['subscriber_id'] ?? 0);
        $subscriber = Subscriber::withTrashed()
            ->where('account_id', $operation->account_id)
            ->find($subscriberId);

        $comment = $this->comment($subscriberId);
        $existing = array_values(array_filter(
            $client->execute($connection, self::MENU.'/print', ['?comment' => $comment]),
            fn (array $row) => isset($row['.id']) && ($row['comment'] ?? $comment) === $comment,
        ));

        if ($subscriber !== null && $this->shouldBeBound($subscriber, (int) $operation->mikrotik_device_id)) {
            $attributes = $this->attributes($subscriber) + ['type' => 'bypassed', 'comment' => $comment, 'disabled' => false];

            if (count($existing) === 1 && $this->matches($existing[0], $attributes)) {
                return ['Binding already in place for '.$this->describe($attributes).'.'];
            }

            $this->assertNoConflict($client, $connection, $attributes, $comment);

            foreach ($existing as $row) {
                $client->execute($connection, self::MENU.'/remove', ['.id' => $row['.id']]);
            }

            $client->execute($connection, self::MENU.'/add', $attributes);

            return ['Pushed binding for '.$this->describe($attributes).'.'];
        }

        foreach ($existing as $row) {
            $client->execute($connection, self::MENU.'/remove', ['.id' => $row['.id']]);
        }

        $mac = $existing[0]['mac-address'] ?? ($operation->payload['mac_address'] ?? null);

        if ($existing !== [] && filled($mac)) {
            $this->dropHosts($client, $connection, (string) $mac);
        }

        return [$existing === [] ? 'No binding was on the router.' : 'Removed binding for '.$this->describe($existing[0]).'.'];
    }

    public function comment(int $subscriberId): string
    {
        return config('subscribers.bindings.comment_prefix', 'macho-billing-binding').'-'.$subscriberId;
    }

    private function operations(Subscriber $subscriber): Builder
    {
        return RouterOperation::query()
            ->where('account_id', $subscriber->account_id)
            ->whereIn('operation', [self::PUSH, self::REMOVE])
            ->where('payload->subscriber_id', (int) $subscriber->id);
    }

    private function queue(Subscriber $subscriber, int $routerId, string $kind, array $binding): RouterOperation
    {
        $user = Auth::guard('web')->user();

        $operation = RouterOperation::query()->create([
            'account_id' => $subscriber->account_id,
            'mikrotik_device_id' => $routerId,
            'user_id' => $user !== null && (int) $user->getAttribute('account_id') === (int) $subscriber->account_id ? $user->getAuthIdentifier() : null,
            'operation' => $kind,
            'status' => RouterOperationStatus::Queued,
            'payload' => ['subscriber_id' => (int) $subscriber->id, 'account_number' => $subscriber->account_number] + $binding,
        ]);

        $this->audit->record('subscriber.binding_requested', $subscriber, context: [
            'operation_id' => $operation->id,
            'operation' => $kind,
            'mikrotik_device_id' => $routerId,
        ] + $binding);

        SyncRouterBinding::dispatch((int) $operation->account_id, (int) $operation->id)->afterCommit();

        return $operation;
    }

    /** @return array<string, string> */
    private function attributes(Subscriber $subscriber): array
    {
        if ($subscriber->mac_address === null) {
            return ['address' => (string) $subscriber->static_ip];
        }

        return $subscriber->static_ip === null
            ? ['mac-address' => $subscriber->mac_address]
            : ['mac-address' => $subscriber->mac_address, 'to-address' => $subscriber->static_ip];
    }

    private function matches(array $row, array $attributes): bool
    {
        foreach (['mac-address', 'address', 'to-address', 'type'] as $key) {
            if (strtoupper((string) ($row[$key] ?? '')) !== strtoupper((string) ($attributes[$key] ?? ''))) {
                return false;
            }
        }

        return ! in_array($row['disabled'] ?? 'false', ['true', 'yes', true], true);
    }

    private function assertNoConflict(RouterClient $client, RouterConnection $connection, array $attributes, string $comment): void
    {
        $checks = [];

        if (isset($attributes['mac-address'])) {
            $checks[] = ['mac-address', $attributes['mac-address']];
        }

        $ip = $attributes['to-address'] ?? $attributes['address'] ?? null;

        if ($ip !== null) {
            $checks[] = ['address', $ip];
            $checks[] = ['to-address', $ip];
        }

        foreach ($checks as [$key, $value]) {
            foreach ($client->execute($connection, self::MENU.'/print', ['?'.$key => $value]) as $row) {
                if (isset($row['.id']) && ($row['comment'] ?? null) !== $comment && strcasecmp((string) ($row[$key] ?? $value), $value) === 0) {
                    throw new BindingException("Another IP binding on the router already uses {$value}.");
                }
            }
        }
    }

    private function dropHosts(RouterClient $client, RouterConnection $connection, string $mac): void
    {
        try {
            foreach ($client->execute($connection, '/ip/hotspot/host/print', ['?mac-address' => $mac]) as $host) {
                if (isset($host['.id'])) {
                    $client->execute($connection, '/ip/hotspot/host/remove', ['.id' => $host['.id']]);
                }
            }
        } catch (RuntimeException) {
            // The binding is gone; a stale host entry expires on its own.
        }
    }

    private function describe(array $row): string
    {
        return implode(' / ', array_filter([$row['mac-address'] ?? null, $row['to-address'] ?? $row['address'] ?? null])) ?: 'this subscriber';
    }
}
