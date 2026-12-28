<?php

namespace App\Services\Sessions;

use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Decides which open sessions an access change should end.
 */
class AccessChange
{
    /**
     * @return array{reason: string, session_ids: list<int>, only_if_no_access: bool}|null
     */
    public function evaluate(Subscriber $changed): ?array
    {
        $accountId = (int) $changed->account_id;

        $sessions = NetworkSession::query()
            ->where('account_id', $accountId)
            ->where('subscriber_id', $changed->getKey())
            ->online()
            ->orderBy('id')
            ->get();

        if ($sessions->isEmpty()) {
            return null;
        }

        $subscriber = Subscriber::withTrashed()->where('account_id', $accountId)->find($changed->getKey());

        if ($subscriber === null) {
            return null;
        }

        if (! $subscriber->hasAccess()) {
            return $this->result('access_removed', $sessions, true);
        }

        $package = $subscriber->package_id === null
            ? null
            : Package::withTrashed()->where('account_id', $accountId)->find($subscriber->package_id);

        if ($package === null || ! $package->supports($subscriber->type)) {
            return $this->result('package_unavailable', $sessions);
        }

        $changes = array_diff_key($changed->getChanges(), ['updated_at' => true]);

        if ($changes !== []) {
            $before = (clone $changed)->setRawAttributes(array_replace($changed->getAttributes(), $changed->getPrevious()), true);

            if ($reason = $this->reduction($before, $changed, $changes, $package)) {
                return $this->result($reason, $sessions);
            }

            // A later save in the same change can hide an expiry reduction.
            if (! array_key_exists('expires_at', $changes)) {
                $reduced = $this->reducedSince($subscriber, $sessions, CarbonImmutable::now('UTC')->subMinute());

                if ($reduced->isNotEmpty()) {
                    return $this->result('expiry_reduced', $reduced);
                }
            }
        } else {
            $reduced = $this->reducedSince($subscriber, $sessions);

            if ($reduced->isNotEmpty()) {
                return $this->result('expiry_reduced', $reduced);
            }
        }

        $routers = $package->routers()->pluck('mikrotik_devices.id')->map(fn ($id) => (int) $id);

        $moved = array_key_exists('mikrotik_device_id', $changes) && $subscriber->mikrotik_device_id !== null;

        $misplaced = $sessions->filter(function (NetworkSession $session) use ($subscriber, $routers, $moved): bool {
            $router = (int) $session->mikrotik_device_id;

            return ($moved && (int) $subscriber->mikrotik_device_id !== $router)
                || ($routers->isNotEmpty() && ! $routers->contains($router));
        });

        return $misplaced->isEmpty() ? null : $this->result('router_changed', $misplaced);
    }

    /** @param  array<string, mixed>  $changes */
    private function reduction(Subscriber $before, Subscriber $after, array $changes, Package $package): ?string
    {
        $was = $before->accessEndsAt();
        $is = $after->accessEndsAt();

        if ($is !== null && ($was === null || $is->lessThan($was))) {
            return 'expiry_reduced';
        }

        foreach (['username', 'access_password', 'type'] as $field) {
            if (array_key_exists($field, $changes)) {
                return 'credentials_changed';
            }
        }

        if (array_key_exists('static_ip', $changes)) {
            return 'static_ip_changed';
        }

        if (array_key_exists('mac_address', $changes) && $after->mac_address !== null) {
            return 'mac_address_changed';
        }

        if (array_key_exists('package_id', $changes) && $before->package_id !== null) {
            $previous = Package::withTrashed()->where('account_id', $after->account_id)->find($before->package_id);

            if ($previous !== null && $this->isDowngrade($previous, $package)) {
                return 'package_reduced';
            }
        }

        return null;
    }

    private function isDowngrade(Package $before, Package $after): bool
    {
        foreach (['download_kbps', 'upload_kbps', 'device_limit', 'burst_download_kbps', 'burst_upload_kbps'] as $field) {
            if ((int) $after->{$field} < (int) $before->{$field}) {
                return true;
            }
        }

        return $after->data_cap_bytes !== null
            && ($before->data_cap_bytes === null || $after->data_cap_bytes < $before->data_cap_bytes);
    }

    /**
     * Used when the event's model carries no record of what changed.
     *
     * @param  Collection<int, NetworkSession>  $sessions
     * @return Collection<int, NetworkSession>
     */
    private function reducedSince(Subscriber $subscriber, Collection $sessions, ?CarbonImmutable $since = null): Collection
    {
        $extension = ServiceExtension::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->id)
            ->latest('id')
            ->first();

        if ($extension === null || $extension->new_expires_at === null
            || ($since !== null && $extension->created_at->lessThan($since))) {
            return collect();
        }

        if ($extension->previous_expires_at !== null && ! $extension->new_expires_at->lessThan($extension->previous_expires_at)) {
            return collect();
        }

        return $sessions->filter(fn (NetworkSession $session) => $session->started_at->lessThanOrEqualTo($extension->created_at));
    }

    /** @param  Collection<int, NetworkSession>  $sessions */
    private function result(string $reason, Collection $sessions, bool $onlyIfNoAccess = false): array
    {
        return [
            'reason' => $reason,
            'session_ids' => $sessions->map(fn (NetworkSession $session) => (int) $session->id)->values()->all(),
            'only_if_no_access' => $onlyIfNoAccess,
        ];
    }
}
