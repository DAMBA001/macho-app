<?php

namespace App\Contracts;

use App\Enums\ServiceExtensionReason;
use App\Models\Package;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

interface SubscriberService
{
    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): Subscriber;

    /** @param  array<string, mixed>  $attributes */
    public function update(Subscriber $subscriber, array $attributes): Subscriber;

    /**
     * Extend service by one package period, starting from the later of now
     * and the current expiry. A repeated $source must not extend twice.
     */
    public function renew(Subscriber $subscriber, Package $package, ServiceExtensionReason $reason, ?Model $source = null): ServiceExtension;

    public function changeExpiry(Subscriber $subscriber, ?CarbonInterface $expiresAt, string $note): ServiceExtension;

    public function compensate(Subscriber $subscriber, int $minutes, string $note): ServiceExtension;

    public function pause(Subscriber $subscriber, ?CarbonInterface $until = null): void;

    public function resume(Subscriber $subscriber): void;

    public function block(Subscriber $subscriber, string $reason): void;

    public function unblock(Subscriber $subscriber): void;

    public function delete(Subscriber $subscriber): void;
}
