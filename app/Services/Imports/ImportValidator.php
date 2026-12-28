<?php

namespace App\Services\Imports;

use App\Enums\PackageStatus;
use App\Enums\Permission;
use App\Enums\SubscriberType;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Subscribers\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Checks parsed CSV rows against the same rules SubscriberService applies.
 */
class ImportValidator
{
    private const DATE_FORMATS = [
        'Y-m-d' => '/^\d{4}-\d{2}-\d{2}$/',
        'Y-m-d H:i' => '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/',
        'Y-m-d H:i:s' => '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
        'Y-m-d\TH:i' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/',
        'Y-m-d\TH:i:s' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/',
    ];

    public function __construct(private readonly PhoneNumber $phones) {}

    public static function timezone(Account $account): string
    {
        return $account->timezone ?: (string) config('billing.defaults.timezone');
    }

    /**
     * @param  list<array{row: int, values: array<string, string>, malformed: bool}>  $rows
     * @param  list<int>|null  $only  Row numbers to check. Duplicates are still found across the whole file.
     * @return list<array{row: int, display: array<string, string|null>, errors: list<string>, attributes: array<string, mixed>}>
     */
    public function validate(Account $account, array $rows, ?User $actor, ?array $only = null): array
    {
        $occurrences = [];

        foreach ($rows as $row) {
            $key = Str::lower(trim($row['values']['username']));

            if ($key !== '') {
                $occurrences[$key][] = $row['row'];
            }
        }

        if ($only !== null) {
            $wanted = array_flip($only);
            $rows = array_values(array_filter($rows, fn (array $row) => isset($wanted[$row['row']])));
        }

        $usernames = [];
        foreach ($rows as $row) {
            $key = Str::lower(trim($row['values']['username']));
            if ($key !== '' && mb_strlen($key) <= 128) {
                $usernames[$key] = true;
            }
        }

        $context = [
            'account' => $account,
            'timezone' => self::timezone($account),
            'occurrences' => $occurrences,
            'taken' => $this->taken($account, array_map('strval', array_keys($usernames))),
            'packages' => $this->byName(Package::query()
                ->where('account_id', $account->id)
                ->whereIn('status', [PackageStatus::Live->value, PackageStatus::Hidden->value])
                ->with(['routers' => fn ($query) => $query->select('mikrotik_devices.id', 'mikrotik_devices.account_id')])
                ->get()),
            'routers' => $this->byName(MikrotikDevice::query()->where('account_id', $account->id)->get(['id', 'account_id', 'name'])),
            'canSetExpiry' => $actor !== null && Gate::forUser($actor)->allows(Permission::SubscribersChangeExpiry->value),
        ];

        return array_map(fn (array $row) => $this->check($row, $context), $rows);
    }

    private function check(array $row, array $context): array
    {
        $raw = $row['values'];
        $values = array_map(fn (string $value) => trim($value), $raw);
        $password = $raw['password'];
        $errors = [];
        $attributes = [];

        if ($row['malformed']) {
            $errors[] = 'This row does not have the same number of columns as the header.';
        }

        foreach ($values as $column => $value) {
            if ($column !== 'password' && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                $errors[] = "The {$column} column contains unsupported characters.";
            }
        }

        $type = SubscriberType::tryFrom(Str::lower($values['type']));

        if ($values['type'] === '') {
            $errors[] = 'Type is required. Use pppoe or hotspot.';
        } elseif ($type === SubscriberType::Binding) {
            $errors[] = 'IP/MAC bindings need a MAC or IP address, so add them from the Subscribers page.';
            $type = null;
        } elseif ($type === null) {
            $errors[] = 'Type must be pppoe or hotspot.';
        } else {
            $attributes['type'] = $type->value;
        }

        if ($values['name'] === '') {
            $errors[] = 'Name is required.';
        } elseif (mb_strlen($values['name']) > 255) {
            $errors[] = 'Name must be 255 characters or fewer.';
        } else {
            $attributes['name'] = $values['name'];
        }

        $username = $values['username'];

        if ($username !== '') {
            $key = Str::lower($username);
            $shared = $context['occurrences'][$key] ?? [];

            if (mb_strlen($username) > 128) {
                $errors[] = 'Username must be 128 characters or fewer.';
            } elseif (! preg_match('/^[A-Za-z0-9._@+\-]+$/', $username)) {
                $errors[] = 'Username may contain only letters, numbers and . _ - @ +.';
            }

            if (count($shared) > 1) {
                $listed = implode(', ', array_slice($shared, 0, 5)).(count($shared) > 5 ? ' and others' : '');
                $errors[] = "Username is repeated in this file (rows {$listed}).";
            }

            if (isset($context['taken'][$key])) {
                $errors[] = 'Username is already in use or belonged to a deleted subscriber.';
            }

            $attributes['username'] = $username;
        }

        if ($password !== '') {
            $length = mb_strlen($password);

            if (trim($password) === '') {
                $errors[] = 'Password cannot be only spaces.';
            } elseif ($length < 4 || $length > 64) {
                $errors[] = 'Password must be between 4 and 64 characters.';
            } elseif (preg_match('/[\x00-\x1F\x7F]/', $password)) {
                $errors[] = 'Password contains unsupported characters.';
            } else {
                $attributes['access_password'] = $password;
            }
        }

        $phone = $values['phone'];

        if ($phone !== '') {
            try {
                $phone = $this->phones->toE164($phone, $context['account']->country_code);
                $attributes['phone'] = $phone;
            } catch (InvalidArgumentException $e) {
                $errors[] = 'Phone: '.$e->getMessage();
            }
        }

        if ($values['email'] !== '') {
            if (mb_strlen($values['email']) > 255 || Validator::make(['email' => $values['email']], ['email' => 'email'])->fails()) {
                $errors[] = 'Email is not a valid email address.';
            } else {
                $attributes['email'] = $values['email'];
            }
        }

        if ($values['address'] !== '') {
            if (mb_strlen($values['address']) > 255) {
                $errors[] = 'Address must be 255 characters or fewer.';
            } else {
                $attributes['address'] = $values['address'];
            }
        }

        $router = null;
        $routerFailed = false;

        if ($values['router'] !== '') {
            [$router, $problem] = $this->match($context['routers'], $values['router'], 'router');

            if ($problem !== null) {
                $errors[] = $problem;
                $routerFailed = true;
            } else {
                $attributes['mikrotik_device_id'] = (int) $router->id;
            }
        }

        $package = null;

        if ($values['package'] !== '') {
            [$package, $problem] = $this->match($context['packages'], $values['package'], 'package');

            if ($problem !== null) {
                $errors[] = $problem;
            } else {
                $attributes['package_id'] = (int) $package->id;

                if ($type !== null && ! $package->supports($type)) {
                    $errors[] = "Package {$package->name} does not support {$type->value} subscribers.";
                }

                $limited = $package->routers->pluck('id')->map(fn ($id) => (int) $id);

                if (! $routerFailed && $limited->isNotEmpty()) {
                    if ($router === null) {
                        $errors[] = "Package {$package->name} is limited to some routers. Name one of them in the router column.";
                    } elseif (! $limited->contains((int) $router->id)) {
                        $errors[] = "Package {$package->name} is not available on router {$router->name}.";
                    }
                }
            }
        }

        $expires = null;

        if ($values['expires_at'] !== '') {
            $expires = $this->date($values['expires_at'], $context['timezone']);

            if ($expires === null) {
                $errors[] = 'Expiry must be a date such as 2027-01-31 or 2027-01-31 18:00.';
            } elseif (! $context['canSetExpiry']) {
                $errors[] = 'You do not have permission to set an expiry. Leave expires_at blank.';
            } else {
                $attributes['expires_at'] = $expires->utc();
            }
        }

        return [
            'row' => $row['row'],
            'display' => [
                'type' => $values['type'],
                'name' => $values['name'],
                'username' => $username,
                'password' => $password === '' ? 'Generated' : 'Provided',
                'phone' => $phone,
                'email' => $values['email'],
                'address' => $values['address'],
                'package' => $package?->name ?? $values['package'],
                'router' => $router?->name ?? $values['router'],
                'expires_at' => $expires?->format('j M Y, H:i') ?? $values['expires_at'],
            ],
            'errors' => $errors,
            'attributes' => $attributes,
        ];
    }

    /**
     * @return array{0: ?object, 1: ?string}
     */
    private function match(array $index, string $name, string $label): array
    {
        $candidates = $index[Str::lower($name)] ?? [];
        $shown = Str::limit($name, 60);

        if ($candidates === []) {
            return [null, $label === 'package'
                ? "No live or hidden package is named {$shown}."
                : "No router is named {$shown}."];
        }

        if (count($candidates) === 1) {
            return [$candidates[0], null];
        }

        $exact = array_values(array_filter($candidates, fn ($candidate) => trim((string) $candidate->name) === $name));

        if (count($exact) === 1) {
            return [$exact[0], null];
        }

        return [null, "More than one {$label} is named {$shown}. Rename one so the names are unique."];
    }

    private function byName(iterable $models): array
    {
        $index = [];

        foreach ($models as $model) {
            $index[Str::lower(trim((string) $model->name))][] = $model;
        }

        return $index;
    }

    /** @param  list<string>  $usernames */
    private function taken(Account $account, array $usernames): array
    {
        $taken = [];

        foreach (array_chunk($usernames, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));

            $found = Subscriber::withTrashed()
                ->where('account_id', $account->id)
                ->whereRaw("LOWER(username) IN ({$placeholders})", $chunk)
                ->pluck('username');

            foreach ($found as $username) {
                $taken[Str::lower((string) $username)] = true;
            }
        }

        return $taken;
    }

    private function date(string $value, string $timezone): ?CarbonImmutable
    {
        foreach (self::DATE_FORMATS as $format => $pattern) {
            if (! preg_match($pattern, $value)) {
                continue;
            }

            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value, $timezone);
            } catch (Throwable) {
                return null;
            }

            if ($date === false || $date === null || $date->format($format) !== $value) {
                return null;
            }

            return $date->year >= 2000 && $date->year < 2100 ? $date : null;
        }

        return null;
    }
}
