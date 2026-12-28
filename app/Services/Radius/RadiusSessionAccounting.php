<?php

namespace App\Services\Radius;

use App\Contracts\AuditLogger;
use App\Contracts\SessionAccounting;
use App\Contracts\SessionController;
use App\Data\AccountingUpdate;
use App\Enums\AuditSource;
use App\Jobs\Radius\DisconnectExhaustedSubscriber;
use App\Jobs\Radius\FairUseDisconnect;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RadiusSessionAccounting implements SessionAccounting
{
    public const START = 'Start';

    public const INTERIM = 'Interim-Update';

    public const STOP = 'Stop';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public static function statusType(string $value): ?string
    {
        return match (strtolower(trim($value))) {
            'start', '1' => self::START,
            'stop', '2' => self::STOP,
            'interim-update', 'alive', '3' => self::INTERIM,
            default => null,
        };
    }

    public function record(AccountingUpdate $update): NetworkSession
    {
        $accountId = RadiusValues::accountFor($this->tenant, $update->router);
        $status = self::statusType($update->statusType)
            ?? throw new InvalidArgumentException('Unsupported accounting status type.');

        if ($update->sessionKey === '') {
            throw new InvalidArgumentException('An accounting record needs a session key.');
        }

        return DB::transaction(fn () => $this->apply($accountId, $status, $update), 3);
    }

    public function closeStale(): int
    {
        $accountId = $this->tenant->require();
        $now = CarbonImmutable::now();
        $missed = max(1, (int) config('radius.stale.missed_updates', config('billing.radius.stale_after_missed_updates', 4)));
        // Routers may keep their own interval, so never close sooner than that one allows.
        $floor = max(60, (int) config('billing.radius.interim_seconds', 300), RadiusValues::interim(null));
        $closed = 0;

        NetworkSession::query()
            ->where('account_id', $accountId)
            ->online()
            ->where('last_update_at', '<', $now->subSeconds($floor * $missed))
            ->with(['subscriber' => fn ($query) => $query->withTrashed()->with('package')])
            ->chunkById(200, function ($sessions) use ($accountId, $now, $missed, $floor, &$closed): void {
                foreach ($sessions as $session) {
                    $interval = max($floor, RadiusValues::interim($session->subscriber?->package));

                    if ($session->last_update_at->greaterThanOrEqualTo($now->subSeconds($interval * $missed))) {
                        continue;
                    }

                    $closed += NetworkSession::query()
                        ->where('account_id', $accountId)
                        ->whereKey($session->getKey())
                        ->whereNull('stopped_at')
                        ->where('last_update_at', $session->last_update_at)
                        ->update([
                            'stopped_at' => $session->last_update_at,
                            'terminate_cause' => NetworkSession::STALE,
                        ]);
                }
            });

        if ($closed > 0) {
            $this->audit->record('radius.stale_sessions_closed', context: ['sessions' => $closed], source: AuditSource::System);
        }

        return $closed;
    }

    /** Close every open session on a router that restarted or stopped accounting. */
    public function closeRouter(MikrotikDevice $router, string $cause, CarbonImmutable $at): int
    {
        $accountId = RadiusValues::accountFor($this->tenant, $router);

        $closed = NetworkSession::query()
            ->where('account_id', $accountId)
            ->where('mikrotik_device_id', $router->getKey())
            ->online()
            ->where('last_update_at', '<=', $at->utc())
            ->update(['stopped_at' => $at->utc(), 'terminate_cause' => $cause]);

        if ($closed > 0) {
            $this->audit->record('radius.router_sessions_closed', $router, context: ['sessions' => $closed, 'cause' => $cause], source: AuditSource::Api);
        }

        return $closed;
    }

    private function apply(int $accountId, string $status, AccountingUpdate $update): NetworkSession
    {
        $routerId = (int) $update->router->getKey();
        $key = RadiusValues::text($update->sessionKey, 128);
        $at = $update->occurredAt->utc()->startOfSecond();
        $mac = RadiusValues::mac($update->macAddress);
        $ip = RadiusValues::ip($update->framedIp);
        $service = RadiusValues::service($update->serviceType);

        $existing = $this->sessionQuery($accountId, $routerId, $key)->first(['id', 'subscriber_id']);
        $subscriberId = $existing?->subscriber_id ?? RadiusValues::subscriber($accountId, $update->username)?->getKey();

        // Lock the subscriber before the session so concurrent records queue in one order.
        $subscriber = $subscriberId === null ? null : Subscriber::withTrashed()
            ->where('account_id', $accountId)
            ->whereKey($subscriberId)
            ->lockForUpdate()
            ->first();

        $created = false;

        if ($existing === null) {
            $created = NetworkSession::query()->insertOrIgnore([
                'account_id' => $accountId,
                'mikrotik_device_id' => $routerId,
                'subscriber_id' => $subscriber?->getKey(),
                'session_key' => $key,
                'acct_session_id' => RadiusValues::text($update->acctSessionId, 128),
                'username' => RadiusValues::text($update->username, 128),
                'service_type' => $service ?? $subscriber?->type?->value,
                'framed_ip' => $ip,
                'mac_address' => $mac,
                'started_at' => $at,
                'last_update_at' => $at,
                'upload_bytes' => 0,
                'download_bytes' => 0,
            ]) === 1;
        }

        $session = $this->sessionQuery($accountId, $routerId, $key)->lockForUpdate()->firstOrFail();

        // A disconnected session stays closed but still takes the router's final usage.
        $disconnected = ! $created && $session->stopped_at !== null && $session->terminate_cause === NetworkSession::DISCONNECTED;

        if (! $created && ! $disconnected && $session->stopped_at !== null && ! in_array($session->terminate_cause, [NetworkSession::STALE, NetworkSession::REPLACED], true)) {
            return $session;
        }

        $upload = max($session->upload_bytes, $update->uploadBytes);
        $download = max($session->download_bytes, $update->downloadBytes);
        $used = ($upload - $session->upload_bytes) + ($download - $session->download_bytes);
        $newer = $at->greaterThan($session->last_update_at);

        $session->fill([
            'subscriber_id' => $session->subscriber_id ?? $subscriber?->getKey(),
            'upload_bytes' => $upload,
            'download_bytes' => $download,
            'framed_ip' => $ip ?? $session->framed_ip,
            'mac_address' => $mac ?? $session->mac_address,
            'service_type' => $service ?? $session->service_type,
        ]);

        if ($status === self::START && $at->lessThan($session->started_at)) {
            $session->started_at = $at;
        }

        if ($newer) {
            $session->last_update_at = $at;
        }

        if ($status === self::STOP && ! $disconnected) {
            $session->stopped_at = $at->lessThan($session->started_at) ? $session->started_at : $at;
            $session->terminate_cause = $update->terminateCause === null || $update->terminateCause === ''
                ? null
                : RadiusValues::text($update->terminateCause, 64);
        } elseif ($status === self::INTERIM && $newer && $session->terminate_cause === NetworkSession::STALE) {
            $session->stopped_at = null;
            $session->terminate_cause = null;
        }

        $session->save();

        if ($created && $status === self::START) {
            // RouterOS reuses session IDs, so an older open session with this ID lost its Stop.
            NetworkSession::query()
                ->where('account_id', $accountId)
                ->where('mikrotik_device_id', $routerId)
                ->where('acct_session_id', $session->acct_session_id)
                ->whereKeyNot($session->getKey())
                ->online()
                ->where('started_at', '<=', $at)
                ->update(['stopped_at' => $at, 'terminate_cause' => NetworkSession::REPLACED]);
        }

        if ($subscriber !== null) {
            if ($created && $status !== self::STOP && $session->mac_address !== null) {
                NetworkSession::query()
                    ->where('account_id', $accountId)
                    ->where('subscriber_id', $subscriber->getKey())
                    ->where('mikrotik_device_id', $routerId)
                    ->where('mac_address', $session->mac_address)
                    ->whereKeyNot($session->getKey())
                    ->online()
                    ->where('started_at', '<=', $at)
                    ->update(['stopped_at' => $at, 'terminate_cause' => NetworkSession::REPLACED]);
            }

            $changes = [];

            if ($used > 0) {
                $changes['data_used_bytes'] = (int) $subscriber->data_used_bytes + $used;
            }

            if ($subscriber->last_online_at === null || $at->greaterThan($subscriber->last_online_at)) {
                $changes['last_online_at'] = $at;
            }

            if ($changes !== []) {
                Subscriber::withTrashed()
                    ->where('account_id', $accountId)
                    ->whereKey($subscriber->getKey())
                    ->toBase()
                    ->update($changes);
            }

            if ($used > 0 && $subscriber->package_id !== null && app()->bound(SessionController::class)) {
                $package = $subscriber->package;
                $cap = $package?->data_cap_bytes;
                $total = $changes['data_used_bytes'];

                if ($cap !== null && $total >= $cap && $session->isOnline()) {
                    DisconnectExhaustedSubscriber::dispatch($accountId, (int) $subscriber->getKey())->afterCommit();
                } elseif ($package?->fairUseAt($total) !== null && $package->fairUseAt((int) $subscriber->data_used_bytes) === null) {
                    // Only the record that crosses the limit disconnects, so later logins keep the new treatment.
                    FairUseDisconnect::dispatchFor($subscriber);
                }
            }
        }

        return $session;
    }

    private function sessionQuery(int $accountId, int $routerId, string $key): Builder
    {
        return NetworkSession::query()
            ->where('account_id', $accountId)
            ->where('mikrotik_device_id', $routerId)
            ->where('session_key', $key);
    }
}
