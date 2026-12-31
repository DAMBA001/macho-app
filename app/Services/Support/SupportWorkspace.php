<?php

namespace App\Services\Support;

use App\Enums\PackageStatus;
use App\Models\Account;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class SupportWorkspace
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function account(): Account
    {
        return $this->tenant->account();
    }

    public function timezone(Account $account): string
    {
        return $account->timezone ?: (string) config('billing.defaults.timezone');
    }

    /** @return Collection<int, User> */
    public function staff(Account $account, ?User $current = null): Collection
    {
        $staff = User::query()
            ->where('account_id', $account->id)
            ->orderBy('name')
            ->get(['id', 'account_id', 'name', 'is_active'])
            ->filter(fn (User $user) => $user->isActiveStaff())
            ->values();

        if ($current !== null && (int) $current->account_id === (int) $account->id && ! $staff->contains('id', $current->id)) {
            $staff->push($current);
        }

        return $staff;
    }

    /** @return Collection<int, Subscriber> */
    public function subscriberOptions(Account $account, ?Subscriber $selected = null): Collection
    {
        $options = Subscriber::query()
            ->where('account_id', $account->id)
            ->orderBy('name')
            ->limit((int) config('support.subscriber_options'))
            ->get(['id', 'account_id', 'account_number', 'name', 'phone']);

        if ($selected !== null && ! $options->contains('id', $selected->id)) {
            $options->prepend($selected);
        }

        return $options;
    }

    public function subscriber(Account $account, mixed $id, string $field = 'subscriber_id'): Subscriber
    {
        $subscriber = is_numeric($id)
            ? Subscriber::query()->where('account_id', $account->id)->find((int) $id)
            : null;

        return $subscriber ?? throw ValidationException::withMessages([$field => 'Choose a subscriber from this workspace.']);
    }

    public function assignee(Account $account, mixed $id, ?int $current = null): ?int
    {
        if ($id === null) {
            return null;
        }

        $id = (int) $id;

        if ($current !== null && $id === $current) {
            return $id;
        }

        $user = User::query()->where('account_id', $account->id)->find($id);

        if ($user === null || ! $user->isActiveStaff()) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose an active staff member of this workspace.']);
        }

        return (int) $user->id;
    }

    /** @return Collection<int, Package> */
    public function packages(Account $account): Collection
    {
        return Package::query()
            ->where('account_id', $account->id)
            ->whereIn('status', [PackageStatus::Live->value, PackageStatus::Hidden->value])
            ->with('routers')
            ->ordered()
            ->get();
    }

    public function isSellable(Package $package): bool
    {
        return ! $package->trashed() && in_array($package->status, [PackageStatus::Live, PackageStatus::Hidden], true);
    }

    public function package(Account $account, mixed $id, ?int $current = null): ?Package
    {
        if ($id === null) {
            return null;
        }

        $package = Package::withTrashed()->where('account_id', $account->id)->find((int) $id);

        if ($package === null) {
            throw ValidationException::withMessages(['package_id' => 'Choose a package from this workspace.']);
        }

        if ((int) $package->id !== $current && ! $this->isSellable($package)) {
            throw ValidationException::withMessages(['package_id' => 'This package is not available for assignment.']);
        }

        return $package;
    }

    public function actor(Account $account): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && (int) $user->account_id === (int) $account->id ? $user : null;
    }

    /** @param  array<string, mixed>  $attributes */
    public function normalize(array $attributes): array
    {
        foreach ($attributes as $key => $value) {
            if ($value instanceof BackedEnum) {
                $attributes[$key] = $value->value;
            } elseif (is_string($value)) {
                $value = trim($value);
                $attributes[$key] = $value === '' ? null : $value;
            }
        }

        return $attributes;
    }

    /** Parse a service-level date. Strings without an offset are UTC. */
    public function date(string $field, mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            if ($value instanceof DateTimeInterface) {
                $date = CarbonImmutable::instance($value)->utc();
            } elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
                $date = CarbonImmutable::parse($value, 'UTC')->utc();
            } else {
                throw new InvalidArgumentException;
            }
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'Enter a valid date and time.']);
        }

        if ($date->year < 2000 || $date->year >= 2100) {
            throw ValidationException::withMessages([$field => 'Enter a date between 2000 and 2099.']);
        }

        return $date->startOfSecond();
    }

    /** @return list<string> */
    public function localDateRules(): array
    {
        return ['nullable', 'date_format:Y-m-d\TH:i', 'after:2000-01-01', 'before:2100-01-01'];
    }

    /** Convert a datetime-local form value in the workspace timezone to UTC. */
    public function fromLocal(Account $account, ?string $value, ?DateTimeInterface $current = null): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }

        $timezone = $this->timezone($account);

        if ($current !== null && CarbonImmutable::instance($current)->setTimezone($timezone)->format('Y-m-d\TH:i') === $value) {
            return CarbonImmutable::instance($current)->utc();
        }

        return CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, $timezone)->utc();
    }

    /** @return list<string> */
    public function idRules(): array
    {
        return ['nullable', 'integer', 'min:1', 'max:9223372036854775807'];
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(now())->utc()->startOfSecond();
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function snapshot(Model $model, array $fields, bool $original = false): array
    {
        $values = [];

        foreach ($fields as $field) {
            $value = $original ? $model->getOriginal($field) : $model->getAttribute($field);

            $values[$field] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->utc()->toIso8601String(),
                default => $value,
            };
        }

        return $values;
    }

    public function searchTerm(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search))).'%';
    }
}
