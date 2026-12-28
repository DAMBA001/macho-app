<?php

namespace App\Services\Sessions;

use App\Contracts\AuditLogger;
use App\Contracts\SessionController;
use App\Enums\SubscriberType;
use App\Models\NetworkSession;
use App\Models\RouterConnection;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RadiusSessionController implements SessionController
{
    public const TERMINATE_CAUSE = 'Admin-Reset';

    public function __construct(
        private readonly DisconnectTransport $transport,
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function disconnect(NetworkSession $session): void
    {
        $this->end($session, 'requested');
    }

    public function disconnectSubscriber(Subscriber $subscriber): void
    {
        $accountId = $this->tenant->require();

        if (! $subscriber->exists || (int) $subscriber->account_id !== $accountId) {
            throw (new ModelNotFoundException)->setModel(Subscriber::class, [$subscriber->getKey()]);
        }

        $sessions = NetworkSession::query()
            ->where('account_id', $accountId)
            ->where('subscriber_id', $subscriber->getKey())
            ->online()
            ->orderBy('id')
            ->get();

        $this->endAll($sessions, 'requested');
    }

    /**
     * Disconnect every given session, continuing after a failure.
     *
     * @param  iterable<NetworkSession>  $sessions
     */
    public function endAll(iterable $sessions, string $reason): void
    {
        $failure = null;
        $unreachable = [];

        foreach ($sessions as $session) {
            if (isset($unreachable[$session->mikrotik_device_id])) {
                continue;
            }

            try {
                $this->end($session, $reason);
            } catch (SessionDisconnectException $exception) {
                $failure ??= $exception;

                if ($exception->unreachable) {
                    $unreachable[$session->mikrotik_device_id] = true;
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    public function end(NetworkSession $session, string $reason): void
    {
        $accountId = $this->tenant->require();

        if (! $session->exists || (int) $session->account_id !== $accountId) {
            throw (new ModelNotFoundException)->setModel(NetworkSession::class, [$session->getKey()]);
        }

        $lock = Cache::lock('sessions:disconnect:'.$session->getKey(), 120);

        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            throw new SessionDisconnectException('This session is already being disconnected.');
        }

        try {
            $stored = NetworkSession::query()->where('account_id', $accountId)->find($session->getKey())
                ?? throw (new ModelNotFoundException)->setModel(NetworkSession::class, [$session->getKey()]);

            if ($stored->stopped_at === null) {
                $reply = $this->request($stored);

                if (! $reply->accepted && ! $reply->sessionGone()) {
                    throw new SessionDisconnectException('The router refused to disconnect this session.');
                }

                $stoppedAt = CarbonImmutable::now('UTC');

                // network_sessions has no timestamp columns, so write through the query builder.
                $closed = NetworkSession::query()
                    ->where('account_id', $accountId)
                    ->whereKey($stored->getKey())
                    ->online()
                    ->toBase()
                    ->update(['stopped_at' => $stoppedAt, 'terminate_cause' => self::TERMINATE_CAUSE]);

                $this->audit->record('session.disconnected', $stored, [], [
                    'stopped_at' => $stoppedAt->toIso8601String(),
                ], [
                    'reason' => $reason,
                    'username' => $stored->username,
                    'subscriber_id' => $stored->subscriber_id,
                    'mikrotik_device_id' => $stored->mikrotik_device_id,
                    'already_gone' => $reply->sessionGone(),
                    'closed' => $closed === 1,
                    'simulated' => $this->transport instanceof FakeDisconnectTransport,
                ]);

                $stored = NetworkSession::query()->where('account_id', $accountId)->findOrFail($stored->getKey());
            }

            $session->setRawAttributes($stored->getAttributes(), true);
        } finally {
            $lock->release();
        }
    }

    private function request(NetworkSession $session): DisconnectReply
    {
        $connection = RouterConnection::query()
            ->where('account_id', $session->account_id)
            ->where('mikrotik_device_id', $session->mikrotik_device_id)
            ->first();

        if ($connection === null
            || ! TunnelRange::configured()->isRouterAddress($connection->tunnel_ip)
            || blank($connection->radius_secret)) {
            throw new SessionDisconnectException('This router has no tunnel connection for disconnect requests.', unreachable: true);
        }

        $port = (int) config('network.radius.coa_port');

        if ($port < 1 || $port > 65535) {
            throw new SessionDisconnectException('The disconnect port is invalid.');
        }

        $reply = null;

        foreach ($this->identities($session) as $attributes) {
            $answer = $this->transport->send(new DisconnectRequest(
                (string) $connection->tunnel_ip,
                $port,
                (string) $connection->radius_secret,
                $attributes,
                (int) $session->getKey(),
            ));

            if ($answer->accepted) {
                return $answer;
            }

            $reply ??= $answer;
        }

        return $reply ?? throw new SessionDisconnectException('This session cannot be identified in a disconnect request.');
    }

    /**
     * RouterOS finds PPP sessions by User-Name and Acct-Session-Id and
     * HotSpot sessions by Framed-IP-Address. Both are tried only when the
     * kind of session is unknown.
     *
     * @return list<array<int, string>>
     */
    private function identities(NetworkSession $session): array
    {
        $ppp = array_filter([
            RadiusPacket::USER_NAME => (string) $session->username,
            RadiusPacket::ACCT_SESSION_ID => (string) $session->acct_session_id,
        ], fn (string $value) => $value !== '');

        $hotspot = filter_var($session->framed_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? [RadiusPacket::FRAMED_IP_ADDRESS => inet_pton($session->framed_ip)]
            : [];

        $ordered = match ($this->isHotspot($session)) {
            true => [$hotspot !== [] ? $hotspot : $ppp],
            false => [$ppp !== [] ? $ppp : $hotspot],
            null => [$ppp, $hotspot],
        };

        return array_values(array_filter($ordered));
    }

    private function isHotspot(NetworkSession $session): ?bool
    {
        $service = Str::lower((string) $session->service_type);

        if (str_contains($service, 'hotspot') || $service === 'login-user') {
            return true;
        }

        if (str_contains($service, 'ppp') || $service === 'framed-user') {
            return false;
        }

        if ($session->subscriber_id === null) {
            return null;
        }

        $type = Subscriber::withTrashed()
            ->where('account_id', $session->account_id)
            ->whereKey($session->subscriber_id)
            ->value('type');

        return match ($type) {
            SubscriberType::Hotspot => true,
            SubscriberType::Pppoe => false,
            default => null,
        };
    }
}
