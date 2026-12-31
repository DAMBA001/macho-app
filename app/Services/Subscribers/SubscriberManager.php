<?php

namespace App\Services\Subscribers;

use App\Contracts\AuditLogger;
use App\Contracts\SequenceGenerator;
use App\Contracts\SubscriberService;
use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Events\SubscriberAccessChanged;
use App\Events\SubscriberCreated;
use App\Events\SubscriberRenewed;
use App\Jobs\Radius\FairUseDisconnect;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class SubscriberManager implements SubscriberService
{
    private const EDITABLE = [
        'type', 'name', 'username', 'access_password', 'phone', 'email', 'address',
        'package_id', 'site_id', 'mikrotik_device_id',
        'static_ip', 'mac_address', 'grace_until',
        'discount_type', 'discount_value', 'discount_ends_at',
    ];

    private const ACCESS_FIELDS = [
        'type', 'username', 'access_password', 'package_id', 'mikrotik_device_id',
        'static_ip', 'mac_address', 'grace_until',
    ];

    private const DATE_FIELDS = ['expires_at', 'grace_until', 'discount_ends_at'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
        private readonly SequenceGenerator $sequences,
        private readonly PhoneNumber $phones,
        private readonly SubscriberPackages $packages,
        private readonly BindingManager $bindings,
    ) {}

    /**
     * A subscriber created without an expires_at key starts expired, so
     * access begins with the first renewal. Pass expires_at => null for no expiry.
     */
    public function create(array $attributes): Subscriber
    {
        $account = $this->account();
        $data = $this->prepare($attributes, $account, null);

        return $this->guardingUsername(fn () => DB::transaction(function () use ($account, $data) {
            $number = $this->nextAccountNumber($account);
            $data['username'] = $data['username'] ?? $this->generateUsername($account, $number);
            $this->assertUsernameFree($account, $data['username']);
            $this->assertAddressesFree($account, $data, null);

            $subscriber = new Subscriber($data);
            $subscriber->account_id = $account->id;
            $subscriber->account_number = $number;
            $subscriber->status = SubscriberStatus::Active;

            if (! array_key_exists('expires_at', $data)) {
                $subscriber->expires_at = $this->now();
            }

            // A subscriber who starts expired gets grace only after the first renewal.
            if (! array_key_exists('grace_until', $data) && $subscriber->expires_at?->greaterThan($this->now())) {
                $subscriber->grace_until = $this->graceFor($subscriber, $subscriber->expires_at);
            }

            if ($subscriber->access_password === null && $subscriber->type !== SubscriberType::Binding) {
                $subscriber->access_password = $this->generatePassword();
            }

            $subscriber->save();

            $created = array_keys($data + ['account_number' => null, 'expires_at' => null]);

            if ($subscriber->grace_until !== null && ! in_array('grace_until', $created, true)) {
                $created[] = 'grace_until';
            }

            $this->audit->record('subscriber.created', $subscriber, [], $this->snapshot($subscriber, $created));

            SubscriberCreated::dispatch($subscriber);
            $this->syncBinding($subscriber);

            return $subscriber;
        }));
    }

    public function update(Subscriber $subscriber, array $attributes): Subscriber
    {
        return $this->guardingUsername(fn () => $this->locked($subscriber, function (Subscriber $locked, Account $account) use ($attributes) {
            $data = $this->prepare($attributes, $account, $locked);

            if (array_key_exists('username', $data) && $data['username'] !== $locked->username) {
                $this->assertUsernameFree($account, $data['username'], $locked);
            }

            $this->assertAddressesFree($account, $data, $locked);
            $wasBinding = $locked->type === SubscriberType::Binding;

            $previousPackage = (int) $locked->package_id;
            $locked->fill($data);
            $reassigned = $locked->isDirty(['package_id', 'type']);

            if ($reassigned && ! array_key_exists('grace_until', $data) && $this->hasRemainingTime($locked)) {
                $locked->grace_until = $this->graceFor($locked, $locked->expires_at);
            }

            if ($wasBinding && $locked->type !== SubscriberType::Binding && $locked->access_password === null) {
                $locked->access_password = $this->generatePassword();
            }

            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return $locked;
            }

            $old = $this->snapshot($locked, $changed, original: true);
            $locked->save();

            $this->audit->record('subscriber.updated', $locked, $old, $this->snapshot($locked, $changed));

            if (array_intersect($changed, self::ACCESS_FIELDS) !== []) {
                SubscriberAccessChanged::dispatch($locked);
                $this->syncBinding($locked, $wasBinding);
            }

            if ($reassigned && (int) $locked->data_used_bytes > 0) {
                $used = (int) $locked->data_used_bytes;

                if ($this->packageOf($locked)?->fairUseAt($used) !== null) {
                    FairUseDisconnect::dispatchFor($locked);
                } elseif ($previousPackage > 0 && Package::withTrashed()->where('account_id', $account->id)->find($previousPackage)?->fairUseAt($used) === Package::FUP_THROTTLE) {
                    FairUseDisconnect::dispatchFor($locked, FairUseDisconnect::LIFTED);
                }
            }

            return $locked;
        }));
    }

    public function renew(Subscriber $subscriber, Package $package, ServiceExtensionReason $reason, ?Model $source = null): ServiceExtension
    {
        if ($reason === ServiceExtensionReason::Reversal) {
            throw new InvalidArgumentException('A reversal cannot renew service.');
        }

        return $this->locked($subscriber, function (Subscriber $locked, Account $account) use ($package, $reason, $source) {
            if ($source !== null) {
                $this->assertSource($source, $account);

                if ($existing = $this->existingExtension($source, $reason, $locked)) {
                    return $existing;
                }
            }

            $this->assertOwned($package, $account);

            if (! $package->supports($locked->type)) {
                throw new SubscriberActionException('This package does not support the subscriber type.');
            }

            $previous = $locked->expires_at;
            $now = $this->now();
            $start = $this->extensionStart($locked, $now)->setTimezone($this->timezone($account));
            $next = $this->utc($package->expiryFrom($start));

            try {
                $extension = DB::transaction(fn () => $this->recordExtension(
                    $locked, $reason, $previous, $next, null, $package->getKey(), $source, $now,
                ));
            } catch (UniqueConstraintViolationException $e) {
                if ($source !== null && ($existing = $this->existingExtension($source, $reason, $locked))) {
                    return $existing;
                }

                throw $e;
            }

            $grace = $package->graceUntil($next, $locked->type);
            $wasThrottled = $this->packageOf($locked)?->fairUseAt((int) $locked->data_used_bytes) === Package::FUP_THROTTLE;

            $fields = $this->withGrace(['expires_at', 'package_id', 'data_used_bytes', 'usage_period_started_at'], $locked, $grace);
            $old = $this->snapshot($locked, $fields);
            $locked->forceFill([
                'expires_at' => $next,
                'grace_until' => $grace,
                'package_id' => $package->getKey(),
                'data_used_bytes' => 0,
                'usage_period_started_at' => $now,
            ])->save();

            $this->audit->record('subscriber.renewed', $locked, $old, $this->snapshot($locked, $fields), [
                'service_extension_id' => $extension->id,
                'reason' => $reason->value,
            ]);

            SubscriberRenewed::dispatch($locked, $extension);
            SubscriberAccessChanged::dispatch($locked);
            $this->syncBinding($locked);

            if ($wasThrottled) {
                FairUseDisconnect::dispatchFor($locked, FairUseDisconnect::LIFTED);
            }

            return $extension;
        });
    }

    /**
     * Take back the time a payment added. Returns the reversal extension,
     * or null when the payment never renewed a subscriber.
     */
    public function reversePayment(Payment $payment): ?ServiceExtension
    {
        $account = $this->account();
        $this->assertOwned($payment, $account);

        $original = ServiceExtension::query()
            ->where('account_id', $account->id)
            ->where('source_type', $payment->getMorphClass())
            ->where('source_id', $payment->getKey())
            ->where('reason', '!=', ServiceExtensionReason::Reversal->value)
            ->orderBy('id')
            ->first();

        if ($original === null || $original->new_expires_at === null) {
            return null;
        }

        return DB::transaction(function () use ($account, $payment, $original) {
            $locked = Subscriber::withTrashed()
                ->where('account_id', $account->id)
                ->whereKey($original->subscriber_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($existing = $this->existingExtension($payment, ServiceExtensionReason::Reversal, $locked)) {
                return $existing;
            }

            $renewedAt = $this->utc($original->created_at)->startOfSecond();
            $before = $original->previous_expires_at;
            $start = $before !== null && $before->greaterThan($renewedAt) ? $this->utc($before) : $renewedAt;
            $seconds = max(0, (int) $start->diffInSeconds($this->utc($original->new_expires_at), false));

            $previous = $locked->expires_at;
            $next = $previous === null ? null : $this->utc($previous)->subSeconds($seconds);
            $note = Str::limit('Payment '.($payment->receipt_number ?: $payment->reference).' reversed', 255, '');

            $extension = $this->recordExtension(
                $locked, ServiceExtensionReason::Reversal, $previous, $next, $note, $original->package_id, $payment,
            );

            $grace = $this->graceFor($locked, $next);

            // Reversing the first activation returns the subscriber to the unpaid start.
            if ($grace !== null && $next->lessThanOrEqualTo($renewedAt) && ! $this->hadServiceBefore($locked, $original)) {
                $grace = null;
            }

            $fields = $this->withGrace(['expires_at'], $locked, $grace);
            $old = $this->snapshot($locked, $fields);
            $locked->forceFill(['expires_at' => $next, 'grace_until' => $grace])->save();

            $this->audit->record('subscriber.payment_reversed', $locked, $old, $this->snapshot($locked, $fields), [
                'service_extension_id' => $extension->id,
                'reversed_extension_id' => $original->id,
                'payment_id' => $payment->id,
                'seconds' => $seconds,
            ]);

            if (! $locked->trashed()) {
                SubscriberAccessChanged::dispatch($locked);
                $this->syncBinding($locked);
            }

            return $extension;
        });
    }

    public function changeExpiry(Subscriber $subscriber, ?CarbonInterface $expiresAt, string $note): ServiceExtension
    {
        $note = $this->requireText('note', $note, 'Give a reason for the expiry change.');

        return $this->locked($subscriber, function (Subscriber $locked) use ($expiresAt, $note) {
            $next = $expiresAt === null ? null : $this->utc($expiresAt);

            return $this->moveExpiry($locked, ServiceExtensionReason::Manual, $next, $note, 'subscriber.expiry_changed');
        });
    }

    public function compensate(Subscriber $subscriber, int $minutes, string $note): ServiceExtension
    {
        $note = $this->requireText('note', $note, 'Give a reason for the compensation.');
        $max = (int) config('subscribers.max_compensation_minutes');

        if ($minutes < 1 || $minutes > $max) {
            throw ValidationException::withMessages(['minutes' => "Compensation must be between 1 and {$max} minutes."]);
        }

        return $this->locked($subscriber, function (Subscriber $locked) use ($minutes, $note) {
            if ($locked->expires_at === null) {
                throw new SubscriberActionException('A subscriber without an expiry cannot be compensated.');
            }

            $next = $this->extensionStart($locked)->addMinutes($minutes);

            return $this->moveExpiry($locked, ServiceExtensionReason::Compensation, $next, $note, 'subscriber.compensated', ['minutes' => $minutes]);
        });
    }

    public function pause(Subscriber $subscriber, ?CarbonInterface $until = null): void
    {
        $this->locked($subscriber, function (Subscriber $locked) use ($until) {
            $this->assertStatus($locked, [SubscriberStatus::Active], 'Only an active subscriber can be paused.');

            $now = $this->now();
            $end = $until === null ? null : $this->utc($until);

            if ($end !== null && $end->lessThanOrEqualTo($now)) {
                throw ValidationException::withMessages(['paused_until' => 'The pause must end in the future.']);
            }

            $this->transition($locked, 'subscriber.paused', [
                'status' => SubscriberStatus::Paused,
                'paused_at' => $now,
                'paused_until' => $end,
            ]);
        });
    }

    public function resume(Subscriber $subscriber): void
    {
        $this->locked($subscriber, function (Subscriber $locked) {
            $this->assertStatus($locked, [SubscriberStatus::Paused], 'Only a paused subscriber can be resumed.');

            $this->transition($locked, 'subscriber.resumed', [
                'status' => SubscriberStatus::Active,
                'expires_at' => $this->expiryAfterPause($locked),
                'paused_at' => null,
                'paused_until' => null,
            ]);
        });
    }

    public function block(Subscriber $subscriber, string $reason): void
    {
        $reason = $this->requireText('block_reason', $reason, 'Give a reason for blocking this subscriber.');

        $this->locked($subscriber, function (Subscriber $locked) use ($reason) {
            $this->assertStatus($locked, [SubscriberStatus::Active, SubscriberStatus::Paused], 'This subscriber is already blocked.');

            $this->transition($locked, 'subscriber.blocked', [
                'status' => SubscriberStatus::Blocked,
                'expires_at' => $this->expiryAfterPause($locked),
                'paused_at' => null,
                'paused_until' => null,
                'blocked_at' => $this->now(),
                'block_reason' => $reason,
            ]);
        });
    }

    public function unblock(Subscriber $subscriber): void
    {
        $this->locked($subscriber, function (Subscriber $locked) {
            $this->assertStatus($locked, [SubscriberStatus::Blocked], 'Only a blocked subscriber can be unblocked.');

            $this->transition($locked, 'subscriber.unblocked', [
                'status' => SubscriberStatus::Active,
                'blocked_at' => null,
                'block_reason' => null,
            ]);
        });
    }

    public function delete(Subscriber $subscriber): void
    {
        $this->locked($subscriber, function (Subscriber $locked) {
            $old = $this->snapshot($locked, ['account_number', 'username', 'name', 'status', 'expires_at']);
            $locked->delete();

            $this->audit->record('subscriber.deleted', $locked, $old);

            SubscriberAccessChanged::dispatch($locked);
            $this->syncBinding($locked);
        });
    }

    private function locked(Subscriber $subscriber, Closure $callback): mixed
    {
        $account = $this->account();
        $this->assertOwned($subscriber, $account);

        return DB::transaction(function () use ($subscriber, $account, $callback) {
            $locked = Subscriber::query()
                ->where('account_id', $account->id)
                ->whereKey($subscriber->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $result = $callback($locked, $account);

            $subscriber->setRawAttributes($locked->getAttributes(), true);
            $subscriber->unsetRelation('package')->unsetRelation('router')->unsetRelation('site');

            return $result === $locked ? $subscriber : $result;
        });
    }

    private function transition(Subscriber $subscriber, string $action, array $changes): void
    {
        $fields = array_keys($changes);
        $previous = $subscriber->expires_at;

        if (array_key_exists('expires_at', $changes) && $previous !== null && $changes['expires_at'] !== null && ! $previous->equalTo($changes['expires_at'])) {
            $grace = $this->graceFor($subscriber, $changes['expires_at']);
            $fields = $this->withGrace($fields, $subscriber, $grace);
            $changes['grace_until'] = $grace;
        }

        $old = $this->snapshot($subscriber, $fields);

        $subscriber->forceFill($changes)->save();

        if (array_key_exists('expires_at', $changes) && $previous !== null && ! $previous->equalTo($subscriber->expires_at)) {
            $this->recordExtension($subscriber, ServiceExtensionReason::Manual, $previous, $subscriber->expires_at, 'Time restored after pause');
        }

        $this->audit->record($action, $subscriber, $old, $this->snapshot($subscriber, $fields));

        SubscriberAccessChanged::dispatch($subscriber);
        $this->syncBinding($subscriber);
    }

    /** Give back the time spent paused while service was still running. */
    private function expiryAfterPause(Subscriber $subscriber): ?CarbonImmutable
    {
        $expires = $subscriber->expires_at;
        $pausedAt = $subscriber->paused_at;

        if ($subscriber->status !== SubscriberStatus::Paused || $expires === null || $pausedAt === null || $expires->lessThanOrEqualTo($pausedAt)) {
            return $expires;
        }

        $seconds = (int) $pausedAt->diffInSeconds($this->now(), true);

        return $this->utc($expires)->addSeconds($seconds);
    }

    private function moveExpiry(Subscriber $subscriber, ServiceExtensionReason $reason, ?CarbonImmutable $next, string $note, string $action, array $context = []): ServiceExtension
    {
        $previous = $subscriber->expires_at;
        $grace = $this->graceFor($subscriber, $next);
        $fields = $this->withGrace(['expires_at'], $subscriber, $grace);
        $old = $this->snapshot($subscriber, $fields);

        $extension = $this->recordExtension($subscriber, $reason, $previous, $next, $note);
        $subscriber->forceFill(['expires_at' => $next, 'grace_until' => $grace])->save();

        $this->audit->record($action, $subscriber, $old, $this->snapshot($subscriber, $fields), $context + [
            'service_extension_id' => $extension->id,
            'note' => $note,
        ]);

        SubscriberAccessChanged::dispatch($subscriber);
        $this->syncBinding($subscriber);

        return $extension;
    }

    private function graceFor(Subscriber $subscriber, ?CarbonInterface $expiresAt): ?CarbonImmutable
    {
        if ($expiresAt === null || $subscriber->type !== SubscriberType::Pppoe) {
            return null;
        }

        return $this->packageOf($subscriber)?->graceUntil($expiresAt, $subscriber->type);
    }

    private function packageOf(Subscriber $subscriber): ?Package
    {
        return $subscriber->package_id === null ? null : Package::withTrashed()
            ->where('account_id', $subscriber->account_id)
            ->find($subscriber->package_id);
    }

    /** @return list<string> */
    private function withGrace(array $fields, Subscriber $subscriber, ?CarbonInterface $grace): array
    {
        return $grace === null && $subscriber->grace_until === null ? $fields : [...$fields, 'grace_until'];
    }

    /** Whether the subscriber is still inside paid time or grace, counting a pause from when it began. */
    private function hasRemainingTime(Subscriber $subscriber): bool
    {
        if ($subscriber->expires_at === null) {
            return false;
        }

        $at = $subscriber->status === SubscriberStatus::Paused && $subscriber->paused_at !== null ? $subscriber->paused_at : $this->now();

        return ! $subscriber->isExpired($at);
    }

    private function hadServiceBefore(Subscriber $subscriber, ServiceExtension $extension): bool
    {
        return ServiceExtension::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->id)
            ->where('id', '<', $extension->id)
            ->where('reason', '!=', ServiceExtensionReason::Reversal->value)
            ->exists();
    }

    private function recordExtension(
        Subscriber $subscriber,
        ServiceExtensionReason $reason,
        ?CarbonInterface $previous,
        ?CarbonInterface $next,
        ?string $note = null,
        ?int $packageId = null,
        ?Model $source = null,
        ?CarbonInterface $at = null,
    ): ServiceExtension {
        $extension = new ServiceExtension([
            'account_id' => $subscriber->account_id,
            'subscriber_id' => $subscriber->id,
            'package_id' => $packageId ?? $subscriber->package_id,
            'user_id' => $this->actorId($subscriber),
            'reason' => $reason,
            'source_type' => $source?->getMorphClass(),
            'source_id' => $source?->getKey(),
            'previous_expires_at' => $previous === null ? null : $this->utc($previous),
            'new_expires_at' => $next === null ? null : $this->utc($next),
            'note' => $note,
        ]);

        if ($at !== null) {
            $extension->created_at = $this->utc($at);
        }

        $extension->save();

        return $extension;
    }

    private function existingExtension(Model $source, ServiceExtensionReason $reason, Subscriber $subscriber): ?ServiceExtension
    {
        $existing = ServiceExtension::query()
            ->where('account_id', $subscriber->account_id)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('reason', $reason->value)
            ->first();

        if ($existing !== null && (int) $existing->subscriber_id !== (int) $subscriber->id) {
            throw new SubscriberActionException('This source has already renewed another subscriber.');
        }

        return $existing;
    }

    private function assertSource(Model $source, Account $account): void
    {
        if (! $source->exists || $source->getKey() === null) {
            throw new InvalidArgumentException('A renewal source must be a saved record.');
        }

        $owner = $source->getAttribute('account_id');

        if ($owner !== null && (int) $owner !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel($source::class, [$source->getKey()]);
        }
    }

    private function extensionStart(Subscriber $subscriber, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= $this->now();
        $expires = $subscriber->expires_at;

        return $expires !== null && $expires->greaterThan($now) ? $this->utc($expires) : $now;
    }

    private function prepare(array $attributes, Account $account, ?Subscriber $current): array
    {
        $allowed = $current === null ? [...self::EDITABLE, 'expires_at'] : self::EDITABLE;

        if ($unknown = array_diff(array_keys($attributes), $allowed)) {
            throw new InvalidArgumentException('Unsupported subscriber attributes: '.implode(', ', $unknown).'.');
        }

        foreach ($attributes as $key => $value) {
            if ($value instanceof BackedEnum) {
                $attributes[$key] = $value->value;
            } elseif (is_string($value) && $key !== 'access_password') {
                $value = trim($value);
                $attributes[$key] = $value === '' ? null : $value;
            }
        }

        foreach (self::DATE_FIELDS as $field) {
            if (isset($attributes[$field])) {
                $attributes[$field] = $this->parseDate($field, $attributes[$field]);
            }
        }

        if (isset($attributes['phone']) && is_string($attributes['phone'])) {
            try {
                $attributes['phone'] = $this->phones->toE164($attributes['phone'], $account->country_code);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['phone' => $e->getMessage()]);
            }
        }

        if (isset($attributes['mac_address']) && is_string($attributes['mac_address'])) {
            $hex = strtoupper(preg_replace('/[:\-.]/', '', $attributes['mac_address']));
            $attributes['mac_address'] = preg_match('/^[0-9A-F]{12}$/', $hex) ? implode(':', str_split($hex, 2)) : $attributes['mac_address'];
        }

        if (array_key_exists('access_password', $attributes) && ($attributes['access_password'] === null || $attributes['access_password'] === '')) {
            unset($attributes['access_password']);
        }

        $required = $current === null ? 'required' : 'sometimes';
        $owned = fn (string $table) => Rule::exists($table, 'id')->where('account_id', $account->id);

        $rules = [
            'type' => [$required, 'required', Rule::enum(SubscriberType::class)],
            'name' => [$required, 'required', 'string', 'max:255'],
            'username' => [$current === null ? 'nullable' : 'required', 'string', 'max:128', 'regex:/^[A-Za-z0-9._@+\-]+$/'],
            'access_password' => ['string', 'min:4', 'max:64'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'package_id' => ['nullable', 'integer', $owned('packages')],
            'site_id' => ['nullable', 'integer', $owned('sites')],
            'mikrotik_device_id' => ['nullable', 'integer', $owned('mikrotik_devices')],
            'static_ip' => ['nullable', 'ip'],
            'mac_address' => ['nullable', 'mac_address'],
            'discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'discount_value' => ['nullable', 'integer', 'min:0'],
        ];

        $rules['username'] = ['sometimes', ...$rules['username']];

        if ($current !== null && ($attributes['username'] ?? null) === $current->username) {
            $rules['username'] = ['sometimes', 'required', 'string', 'max:128'];
        }

        Validator::make($attributes, $rules, [
            'username.regex' => 'The username may contain only letters, numbers and . _ - @ +.',
        ])->validate();

        $data = $attributes;

        foreach (['package_id', 'site_id', 'mikrotik_device_id', 'discount_value'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }

        if (array_key_exists('discount_type', $data) || array_key_exists('discount_value', $data)) {
            $type = array_key_exists('discount_type', $data) ? $data['discount_type'] : $current?->discount_type;
            $value = array_key_exists('discount_value', $data) ? $data['discount_value'] : $current?->discount_value;

            if ($type === 'percent' && (int) $value > 10000) {
                throw ValidationException::withMessages(['discount_value' => 'A percentage discount cannot be more than 100%.']);
            }
        }

        $this->checkAssignment($data, $account, $current);
        $this->checkAddresses($data, $current);

        return $data;
    }

    private function checkAssignment(array &$data, Account $account, ?Subscriber $current): void
    {
        $value = fn (string $field) => array_key_exists($field, $data) ? $data[$field] : $current?->getAttribute($field);

        $type = $value('type');
        $type = $type instanceof SubscriberType ? $type : SubscriberType::from($type);
        $packageId = $value('package_id');
        $routerId = $value('mikrotik_device_id');

        $changed = $current === null
            || $type !== $current->type
            || (int) $packageId !== (int) $current->package_id
            || (int) $routerId !== (int) $current->mikrotik_device_id;

        if (! $changed) {
            return;
        }

        $router = $routerId === null ? null : MikrotikDevice::query()->where('account_id', $account->id)->findOrFail($routerId);

        if ($router !== null && $value('site_id') === null && $router->site_id !== null) {
            $data['site_id'] = (int) $router->site_id;
        }

        if ($packageId === null) {
            return;
        }

        $package = Package::withTrashed()->where('account_id', $account->id)->findOrFail($packageId);
        $samePackage = $current !== null && (int) $packageId === (int) $current->package_id;

        $message = match (true) {
            ! $samePackage && ! $this->packages->isAssignable($package) => 'This package is not available for assignment.',
            ! $package->supports($type) => 'This package does not support the selected subscriber type.',
            ! $this->packages->isAvailableOn($package, $router) => $router === null
                ? 'Choose one of the routers this package is limited to.'
                : 'This package is not available on the selected router.',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['package_id' => $message]);
        }
    }

    private function checkAddresses(array &$data, ?Subscriber $current): void
    {
        $value = fn (string $field) => array_key_exists($field, $data) ? $data[$field] : $current?->getAttribute($field);
        $type = $value('type');
        $type = $type instanceof SubscriberType ? $type : SubscriberType::from($type);
        $ip = $value('static_ip');

        if ($ip !== null && $ip !== $current?->static_ip) {
            $valid = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                && ! in_array($ip, ['0.0.0.0', '255.255.255.255'], true);

            if (! $valid) {
                throw ValidationException::withMessages(['static_ip' => 'Enter a valid IPv4 address.']);
            }
        }

        if ($type !== SubscriberType::Binding) {
            return;
        }

        $routerId = $value('mikrotik_device_id');
        $mac = $value('mac_address');

        $changed = $current === null
            || $current->type !== SubscriberType::Binding
            || (int) $routerId !== (int) $current->mikrotik_device_id
            || $mac !== $current->mac_address
            || $ip !== $current->static_ip;

        if (! $changed) {
            return;
        }

        if ($routerId === null) {
            throw ValidationException::withMessages(['mikrotik_device_id' => 'Choose the router for this binding.']);
        }

        if (! $this->bindings->isManaged($this->bindings->connection((int) $routerId))) {
            throw ValidationException::withMessages(['mikrotik_device_id' => 'Bindings need a router with a managed connection.']);
        }

        if ($mac === null && $ip === null) {
            throw ValidationException::withMessages(['mac_address' => 'Enter a MAC address, an IP address, or both.']);
        }
    }

    /** Static IPs and binding MACs are unique among live subscribers on one router. */
    private function assertAddressesFree(Account $account, array $data, ?Subscriber $current): void
    {
        $value = fn (string $field) => array_key_exists($field, $data) ? $data[$field] : $current?->getAttribute($field);
        $type = $value('type');
        $type = $type instanceof SubscriberType ? $type : SubscriberType::from($type);
        $routerId = $value('mikrotik_device_id');
        $ip = $value('static_ip');
        $mac = $type === SubscriberType::Binding ? $value('mac_address') : null;

        $moved = $current === null || (int) $routerId !== (int) $current->mikrotik_device_id;
        $checkIp = $ip !== null && ($moved || $ip !== $current->static_ip);
        $checkMac = $mac !== null && ($moved || $mac !== $current->mac_address || $current->type !== SubscriberType::Binding);

        if (! $checkIp && ! $checkMac) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['subscriber-addresses:'.$account->id]);
        }

        $others = fn () => Subscriber::query()
            ->where('account_id', $account->id)
            ->when($routerId === null, fn ($query) => $query->whereNull('mikrotik_device_id'), fn ($query) => $query->where('mikrotik_device_id', $routerId))
            ->when($current, fn ($query) => $query->whereKeyNot($current->getKey()));

        if ($checkIp && $others()->where('static_ip', $ip)->exists()) {
            throw ValidationException::withMessages(['static_ip' => 'Another subscriber on this router already uses this IP address.']);
        }

        if ($checkMac && $others()->where('type', SubscriberType::Binding->value)->where('mac_address', $mac)->exists()) {
            throw ValidationException::withMessages(['mac_address' => 'Another binding on this router already uses this MAC address.']);
        }
    }

    private function syncBinding(Subscriber $subscriber, bool $wasBinding = false): void
    {
        if ($wasBinding || $subscriber->type === SubscriberType::Binding) {
            $this->bindings->sync($subscriber);
        }
    }

    private function assertUsernameFree(Account $account, string $username, ?Subscriber $except = null): void
    {
        $taken = Subscriber::withTrashed()
            ->where('account_id', $account->id)
            ->whereRaw('LOWER(username) = ?', [Str::lower($username)])
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->exists();

        if ($taken) {
            throw $this->usernameTaken();
        }
    }

    private function usernameTaken(): ValidationException
    {
        return ValidationException::withMessages(['username' => 'This username is already in use or belonged to a deleted subscriber.']);
    }

    private function guardingUsername(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'username')) {
                throw $this->usernameTaken();
            }

            throw $e;
        }
    }

    private function nextAccountNumber(Account $account): string
    {
        $config = config('subscribers.account_number');
        $prefix = (string) $account->setting('subscriber_prefix', $config['prefix']);

        do {
            $number = $this->sequences->next($account, $config['sequence'], $prefix, $config['padding']);
        } while (Subscriber::withTrashed()->where('account_id', $account->id)->where('account_number', $number)->exists());

        return $number;
    }

    private function generateUsername(Account $account, string $number): string
    {
        $base = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', $number));
        $username = $base;

        while (Subscriber::withTrashed()->where('account_id', $account->id)->whereRaw('LOWER(username) = ?', [$username])->exists()) {
            $username = $base.'-'.Str::lower(Str::random(4));
        }

        return $username;
    }

    private function generatePassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $password = '';

        for ($i = 0; $i < (int) config('subscribers.password_length'); $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    private function account(): Account
    {
        return $this->tenant->account();
    }

    private function assertOwned(Model $model, Account $account): void
    {
        if (! $model->exists || (int) $model->getAttribute('account_id') !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel($model::class, [$model->getKey()]);
        }
    }

    private function assertStatus(Subscriber $subscriber, array $allowed, string $message): void
    {
        if (! in_array($subscriber->status, $allowed, true)) {
            throw new SubscriberActionException($message);
        }
    }

    private function requireText(string $field, string $value, string $message): string
    {
        $value = trim($value);

        if ($value === '') {
            throw ValidationException::withMessages([$field => $message]);
        }

        if (mb_strlen($value) > 255) {
            throw ValidationException::withMessages([$field => 'Use 255 characters or fewer.']);
        }

        return $value;
    }

    private function parseDate(string $field, mixed $value): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return $this->utc($value);
        }

        try {
            if (! is_string($value)) {
                throw new InvalidArgumentException;
            }

            return $this->utc(CarbonImmutable::parse($value, 'UTC'));
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'Enter a valid date and time.']);
        }
    }

    private function actorId(Subscriber $subscriber): ?int
    {
        $user = Auth::guard('web')->user();

        return $user !== null && (int) $user->getAttribute('account_id') === (int) $subscriber->account_id
            ? (int) $user->getAuthIdentifier()
            : null;
    }

    private function snapshot(Subscriber $subscriber, array $fields, bool $original = false): array
    {
        $values = [];

        foreach ($fields as $field) {
            if ($field === 'access_password') {
                $values[$field] = '[redacted]';

                continue;
            }

            $value = $original ? $subscriber->getOriginal($field) : $subscriber->getAttribute($field);

            $values[$field] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => $this->utc($value)->toIso8601String(),
                default => $value,
            };
        }

        return $values;
    }

    private function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }

    private function now(): CarbonImmutable
    {
        return $this->utc(now())->startOfSecond();
    }

    private function utc(DateTimeInterface $value): CarbonImmutable
    {
        return CarbonImmutable::instance($value)->utc();
    }
}
