<?php

namespace App\Services\Network;

use App\Contracts\AuditLogger;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\User;
use App\Services\Subscribers\PhoneNumber;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The staff members who receive router outage and recovery alerts.
 */
class RouterAlertSettings
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PhoneNumber $phones,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, User> */
    public function staff(Account $account): Collection
    {
        return User::query()
            ->where('account_id', $account->id)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user) => $this->eligible($user))
            ->values();
    }

    /**
     * @return array<int, array{email: bool, sms: bool}>
     */
    public function chosen(Account $account): array
    {
        $stored = $account->setting('network.alert_recipients', []);
        $chosen = [];

        foreach (is_array($stored) ? $stored : [] as $entry) {
            $id = is_array($entry) ? (int) ($entry['user_id'] ?? 0) : 0;

            if ($id > 0) {
                $chosen[$id] = ['email' => (bool) ($entry['email'] ?? false), 'sms' => (bool) ($entry['sms'] ?? false)];
            }
        }

        return $chosen;
    }

    /**
     * @return list<array{user: User, email: ?string, phone: ?string}>
     */
    public function recipients(Account $account): array
    {
        $chosen = $this->chosen($account);

        if ($chosen === []) {
            return [];
        }

        $recipients = [];

        foreach (User::query()->where('account_id', $account->id)->whereKey(array_keys($chosen))->orderBy('id')->get() as $user) {
            if (! $this->eligible($user)) {
                continue;
            }

            $choice = $chosen[$user->id];
            $email = $choice['email'] && filled($user->email) ? (string) $user->email : null;
            $phone = $choice['sms'] ? $this->phone($user, $account) : null;

            if ($email !== null || $phone !== null) {
                $recipients[] = ['user' => $user, 'email' => $email, 'phone' => $phone];
            }
        }

        return $recipients;
    }

    public function phone(User $user, Account $account): ?string
    {
        if (blank($user->phone)) {
            return null;
        }

        try {
            return $this->phones->toE164((string) $user->phone, $account->country_code);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  list<int>  $email
     * @param  list<int>  $sms
     */
    public function update(array $email, array $sms): void
    {
        DB::transaction(function () use ($email, $sms): void {
            $account = Account::query()->lockForUpdate()->findOrFail($this->tenant->require());
            $staff = $this->staff($account)->keyBy('id');
            $ids = array_values(array_unique([...$email, ...$sms]));
            sort($ids);

            $max = max(1, (int) config('network.alerts.max_recipients', 20));

            if (count($ids) > $max) {
                throw ValidationException::withMessages(['recipients' => "Choose at most {$max} recipients."]);
            }

            $entries = [];

            foreach ($ids as $id) {
                $user = $staff->get($id);

                if ($user === null) {
                    throw ValidationException::withMessages(['recipients' => 'Choose active staff members of this workspace who can view routers.']);
                }

                $bySms = in_array($id, $sms, true);

                if ($bySms && $this->phone($user, $account) === null) {
                    throw ValidationException::withMessages(['recipients' => "{$user->name} has no valid phone number for SMS alerts."]);
                }

                $entries[] = ['user_id' => $id, 'email' => in_array($id, $email, true), 'sms' => $bySms];
            }

            $settings = $account->settings ?? [];
            $module = is_array($settings['network'] ?? null) ? $settings['network'] : [];
            $old = $module['alert_recipients'] ?? [];
            $settings['network'] = array_merge($module, ['alert_recipients' => $entries]);

            $account->settings = $settings;
            $account->save();

            $this->audit->record('router.alerts_updated', $account, ['alert_recipients' => $old], ['alert_recipients' => $entries]);
        });
    }

    private function eligible(User $user): bool
    {
        return $user->isActiveStaff() && $user->hasPermission(Permission::RoutersView);
    }
}
