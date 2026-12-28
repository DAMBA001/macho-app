<?php

namespace App\Services\Sessions;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Enums\SubscriberStatus;
use App\Events\SubscriberExpired;
use App\Models\NetworkSession;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SubscriberExpiry
{
    public const TABLE = 'subscriber_expirations';

    public function __construct(
        private readonly RadiusSessionController $sessions,
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<int> */
    public static function accountsDue(TenantContext $tenant): array
    {
        $now = CarbonImmutable::now('UTC');

        return $tenant->acrossAccounts(fn () => self::pending($now)->distinct()->pluck('account_id')
            ->merge(self::cutOffCandidates($now)->distinct()->pluck('account_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all());
    }

    public function run(): void
    {
        $accountId = $this->tenant->require();
        $now = CarbonImmutable::now('UTC');

        $this->cutOff($accountId, $now);

        self::pending($now)->where('account_id', $accountId)->chunkById(200, function ($subscribers) use ($accountId): void {
            foreach ($subscribers as $subscriber) {
                try {
                    $this->announce($accountId, (int) $subscriber->id);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    private function announce(int $accountId, int $subscriberId): void
    {
        DB::transaction(function () use ($accountId, $subscriberId): void {
            $subscriber = Subscriber::query()
                ->where('account_id', $accountId)
                ->whereKey($subscriberId)
                ->lockForUpdate()
                ->first();

            if ($subscriber === null || $subscriber->status !== SubscriberStatus::Active || ! $subscriber->isExpired()) {
                return;
            }

            $expiredAt = $subscriber->accessEndsAt()->utc();

            if (! $this->hadService($subscriber, $expiredAt)) {
                return;
            }

            $inserted = DB::table(self::TABLE)->insertOrIgnore([
                'account_id' => $accountId,
                'subscriber_id' => $subscriber->id,
                'expired_at' => $expiredAt,
                'created_at' => CarbonImmutable::now('UTC'),
            ]);

            if ($inserted === 0) {
                return;
            }

            $this->audit->record('subscriber.expired', $subscriber, [], [], [
                'expired_at' => $expiredAt->toIso8601String(),
            ], AuditSource::System);

            SubscriberExpired::dispatch($subscriber);
        });
    }

    /** Subscribers created without an expiry date start expired and never had service. */
    private function hadService(Subscriber $subscriber, CarbonImmutable $expiredAt): bool
    {
        if ($subscriber->created_at === null || $expiredAt->greaterThan($subscriber->created_at)) {
            return true;
        }

        return ServiceExtension::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->id)
            ->exists();
    }

    private function cutOff(int $accountId, CarbonImmutable $now): void
    {
        $unreachable = [];
        $deadline = microtime(true) + 50;

        self::cutOffCandidates($now)->where('account_id', $accountId)->chunkById(100, function ($sessions) use ($accountId, $deadline, &$unreachable): ?bool {
            foreach ($sessions as $session) {
                // The next run picks up whatever is left.
                if (microtime(true) > $deadline) {
                    return false;
                }

                if (isset($unreachable[$session->mikrotik_device_id])) {
                    continue;
                }

                $subscriber = Subscriber::withTrashed()
                    ->where('account_id', $accountId)
                    ->find($session->subscriber_id);

                if ($subscriber === null || $subscriber->hasAccess()) {
                    continue;
                }

                $reason = match (true) {
                    $subscriber->trashed() => 'deleted',
                    $subscriber->status !== SubscriberStatus::Active => $subscriber->status->value,
                    default => 'expired',
                };

                try {
                    $this->sessions->end($session, $reason);
                } catch (SessionDisconnectException $exception) {
                    if ($exception->unreachable) {
                        $unreachable[$session->mikrotik_device_id] = true;
                    }

                    Log::warning('Could not disconnect a session without access.', [
                        'account_id' => $accountId,
                        'network_session_id' => $session->id,
                        'error' => $exception->getMessage(),
                    ]);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            return null;
        });
    }

    /** @return Builder<Subscriber> */
    private static function pending(CarbonImmutable $now): Builder
    {
        $since = $now->subHours(max(1, (int) config('sessions.expiry.notify_within_hours', 24)));

        return Subscriber::query()
            ->where('status', SubscriberStatus::Active->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->where(fn (Builder $query) => $query->whereNull('grace_until')->orWhere('grace_until', '<=', $now))
            ->where(fn (Builder $query) => $query->where('expires_at', '>=', $since)->orWhere('grace_until', '>=', $since))
            ->where(fn (Builder $query) => $query
                ->whereNull('created_at')
                ->orWhereColumn('expires_at', '>', 'created_at')
                ->orWhereColumn('grace_until', '>', 'created_at')
                ->orWhereExists(fn (QueryBuilder $extensions) => $extensions->selectRaw('1')
                    ->from('service_extensions')
                    ->whereColumn('service_extensions.subscriber_id', 'subscribers.id')))
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from(self::TABLE)
                ->whereColumn(self::TABLE.'.subscriber_id', 'subscribers.id')
                ->whereColumn(self::TABLE.'.expired_at', '>=', 'subscribers.expires_at')
                ->where(fn (QueryBuilder $inner) => $inner
                    ->whereNull('subscribers.grace_until')
                    ->orWhereColumn(self::TABLE.'.expired_at', '>=', 'subscribers.grace_until')));
    }

    /** @return Builder<NetworkSession> */
    private static function cutOffCandidates(CarbonImmutable $now): Builder
    {
        return NetworkSession::query()
            ->online()
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('subscribers')
                ->whereColumn('subscribers.id', 'network_sessions.subscriber_id')
                ->whereColumn('subscribers.account_id', 'network_sessions.account_id')
                ->where(fn (QueryBuilder $inner) => $inner
                    ->whereNotNull('subscribers.deleted_at')
                    ->orWhere('subscribers.status', '!=', SubscriberStatus::Active->value)
                    ->orWhere(fn (QueryBuilder $expired) => $expired
                        ->whereNotNull('subscribers.expires_at')
                        ->where('subscribers.expires_at', '<=', $now)
                        ->where(fn (QueryBuilder $grace) => $grace
                            ->whereNull('subscribers.grace_until')
                            ->orWhere('subscribers.grace_until', '<=', $now)))));
    }
}
