<?php

namespace App\Services\Portal;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LogicException;

/** The workspace and signed-in subscriber of one customer portal request. */
final class PortalContext
{
    public const ATTRIBUTE = 'portal.context';

    private ?Subscriber $subscriber = null;

    public function __construct(public readonly Account $account) {}

    public static function of(Request $request): self
    {
        $context = $request->attributes->get(self::ATTRIBUTE);

        return $context instanceof self ? $context : throw new LogicException('The customer portal was not resolved.');
    }

    public function signIn(?Subscriber $subscriber): void
    {
        $this->subscriber = $subscriber;
    }

    public function guest(): ?Subscriber
    {
        return $this->subscriber;
    }

    public function subscriber(): Subscriber
    {
        return $this->subscriber ?? throw new LogicException('No subscriber is signed in to the customer portal.');
    }

    /** @param  array<string, mixed>  $parameters */
    public function url(string $name, array $parameters = []): string
    {
        return route('portal.'.$name, ['slug' => $this->account->slug] + $parameters, false);
    }

    public function timezone(): string
    {
        return $this->account->timezone ?: (string) config('billing.defaults.timezone', 'UTC');
    }

    public function currency(): string
    {
        return strtoupper($this->account->currency ?: (string) config('billing.defaults.currency', 'UGX'));
    }

    public function terms(): ?string
    {
        $terms = $this->account->terms;

        return is_string($terms) && trim($terms) !== '' ? $terms : null;
    }

    public function package(?Subscriber $subscriber = null): ?Package
    {
        $subscriber ??= $this->subscriber();

        return $subscriber->package_id === null
            ? null
            : Package::withTrashed()->where('account_id', $this->account->getKey())->find($subscriber->package_id);
    }

    public function router(?Subscriber $subscriber = null): ?MikrotikDevice
    {
        $subscriber ??= $this->subscriber();

        return $subscriber->mikrotik_device_id === null
            ? null
            : MikrotikDevice::query()->where('account_id', $this->account->getKey())->find($subscriber->mikrotik_device_id);
    }

    /** @return Builder<Invoice> */
    public function invoices(): Builder
    {
        return $this->owned(Invoice::query());
    }

    /** @return Builder<Payment> */
    public function payments(): Builder
    {
        return $this->owned(Payment::query());
    }

    /** @return Builder<NetworkSession> */
    public function sessions(): Builder
    {
        return $this->owned(NetworkSession::query());
    }

    /** @return Builder<Ticket> */
    public function tickets(): Builder
    {
        return $this->owned(Ticket::query());
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function owned(Builder $query): Builder
    {
        return $query
            ->where('account_id', $this->account->getKey())
            ->where('subscriber_id', $this->subscriber()->getKey());
    }
}
