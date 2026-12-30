<?php

namespace App\Services\Radius;

use App\Contracts\AccessAuthorizer;
use App\Data\AccessDecision;
use App\Data\AccessRequest;
use App\Enums\AccessDenialReason;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Models\AccessAttempt;
use App\Models\Account;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class RadiusAccessAuthorizer implements AccessAuthorizer
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly RadiusAttributes $attributes,
    ) {}

    public function authorize(AccessRequest $request): AccessDecision
    {
        $accountId = RadiusValues::accountFor($this->tenant, $request->router);
        $now = CarbonImmutable::now();
        $mac = RadiusValues::mac($request->macAddress);
        $subscriber = RadiusValues::subscriber($accountId, $request->username);

        $reason = $this->workspaceDenial($accountId)
            ?? ($subscriber === null
                ? AccessDenialReason::UnknownUser
                : $this->denial($subscriber, $request, $mac, $now));

        if ($reason !== null) {
            AccessAttempt::query()->create([
                'account_id' => $accountId,
                'mikrotik_device_id' => $request->router->getKey(),
                'subscriber_id' => $subscriber?->getKey(),
                'username' => RadiusValues::text($request->username, 128),
                'mac_address' => $mac,
                'accepted' => false,
                'reason' => $reason->value,
            ]);

            return AccessDecision::deny($reason, $subscriber);
        }

        return new AccessDecision(true, $subscriber, null, $this->attributes->for($subscriber, $subscriber->package, $now));
    }

    /**
     * A suspended or cancelled workspace must not keep its subscribers online
     * through RADIUS, even though the console and portals are already blocked.
     */
    private function workspaceDenial(int $accountId): ?AccessDenialReason
    {
        $status = Account::query()->whereKey($accountId)->value('status');

        return in_array($status, ['suspended', 'cancelled'], true)
            ? AccessDenialReason::WorkspaceSuspended
            : null;
    }

    private function denial(Subscriber $subscriber, AccessRequest $request, ?string $mac, CarbonImmutable $now): ?AccessDenialReason
    {
        $password = (string) $subscriber->access_password;

        if ($subscriber->type === SubscriberType::Binding || $password === '' || ! hash_equals($password, $request->password)) {
            return AccessDenialReason::BadCredentials;
        }

        if (! $subscriber->hasAccess($now)) {
            return match ($subscriber->status) {
                SubscriberStatus::Paused => AccessDenialReason::Paused,
                SubscriberStatus::Blocked => AccessDenialReason::Blocked,
                default => AccessDenialReason::Expired,
            };
        }

        $package = $subscriber->package;

        if ($package === null
            || ! $package->supports($subscriber->type)
            || ! RadiusValues::serviceFits($subscriber->type, RadiusValues::service($request->serviceType))) {
            return AccessDenialReason::NoPackage;
        }

        $routerId = (int) $request->router->getKey();

        if (! $package->isAvailableOn($request->router)
            || (config('radius.enforce_assigned_router', true)
                && $subscriber->mikrotik_device_id !== null
                && (int) $subscriber->mikrotik_device_id !== $routerId)) {
            return AccessDenialReason::WrongRouter;
        }

        $bound = RadiusValues::mac($subscriber->mac_address);

        if ($bound !== null && $bound !== $mac) {
            return AccessDenialReason::MacMismatch;
        }

        if ($this->otherSessions($subscriber, $routerId, $mac) >= max(1, (int) $package->device_limit)) {
            return AccessDenialReason::DeviceLimit;
        }

        if ($package->data_cap_bytes !== null && (int) $subscriber->data_used_bytes >= $package->data_cap_bytes) {
            return AccessDenialReason::DataExhausted;
        }

        if ($package->fairUseAt((int) $subscriber->data_used_bytes) === Package::FUP_BLOCK) {
            return AccessDenialReason::DataExhausted;
        }

        return null;
    }

    /**
     * A session left open by the same device on this router is replaced
     * when the device reconnects, so it does not use up the limit.
     */
    private function otherSessions(Subscriber $subscriber, int $routerId, ?string $mac): int
    {
        return NetworkSession::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->getKey())
            ->online()
            ->when($mac !== null, fn (Builder $query) => $query->where(fn (Builder $other) => $other
                ->where('mikrotik_device_id', '!=', $routerId)
                ->orWhereNull('mac_address')
                ->orWhere('mac_address', '!=', $mac)))
            ->count();
    }
}
