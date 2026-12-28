<?php

namespace App\Services\Staff;

use App\Contracts\AuditLogger;
use App\Enums\Role;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class StaffMemberService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly RolePermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly StaffSessions $sessions,
    ) {}

    /**
     * Serialize changes to an account's staff so the owner check stays true.
     *
     * @template T
     *
     * @param  Closure(User, User): T  $change
     * @return T
     */
    public function change(User $actor, User $member, Closure $change): mixed
    {
        $accountId = $this->tenant->require();

        return DB::transaction(function () use ($accountId, $actor, $member, $change) {
            Account::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();

            $currentActor = User::query()->where('account_id', $accountId)->find($actor->getKey());
            $current = User::query()->where('account_id', $accountId)->find($member->getKey());

            abort_unless($currentActor && $current && $this->permissions->canChangeTeamMember($currentActor, $current), 403);

            $result = $change($currentActor, $current);

            $member->setRawAttributes($current->getAttributes(), true);

            return $result;
        });
    }

    /**
     * Refuse a change that would leave the account without an active owner.
     */
    public function ensureAnotherActiveOwner(User $member): void
    {
        if ($this->permissions->roleOf($member) !== Role::Owner || ! $member->isActiveStaff()) {
            return;
        }

        $others = User::query()
            ->where('account_id', $this->tenant->require())
            ->where('role', Role::Owner->value)
            ->where('is_active', true)
            ->whereKeyNot($member->getKey())
            ->exists();

        abort_unless($others, 422, 'This account must keep at least one active owner.');
    }

    public function isLastActiveOwner(User $user): bool
    {
        if ($user->account_id === null || $this->permissions->roleOf($user) !== Role::Owner || ! $user->isActiveStaff()) {
            return false;
        }

        return ! User::query()
            ->where('account_id', $user->account_id)
            ->where('role', Role::Owner->value)
            ->where('is_active', true)
            ->whereKeyNot($user->getKey())
            ->exists();
    }

    /**
     * Delete a user's own login unless that would leave the account without an active owner.
     */
    public function deleteOwnAccount(User $user, Closure $beforeDelete): void
    {
        if ($user->account_id === null) {
            $beforeDelete();
            $user->delete();

            return;
        }

        DB::transaction(function () use ($user, $beforeDelete): void {
            $account = Account::query()->whereKey($user->account_id)->lockForUpdate()->firstOrFail();
            $current = User::query()->findOrFail($user->getKey());

            if ($this->isLastActiveOwner($current)) {
                throw ValidationException::withMessages([
                    'password' => 'You are the last active owner. Make another team member an owner before deleting your account.',
                ])->errorBag('userDeletion');
            }

            if ((int) $account->owner_user_id === (int) $current->getKey()) {
                $account->update(['owner_user_id' => User::query()
                    ->where('account_id', $account->id)
                    ->where('role', Role::Owner->value)
                    ->where('is_active', true)
                    ->whereKeyNot($current->getKey())
                    ->orderBy('id')
                    ->value('id')]);
            }

            $beforeDelete();
            $user->delete();
        });
    }

    public function updatePhone(User $actor, User $member, ?string $phone): void
    {
        $this->change($actor, $member, function (User $actor, User $member) use ($phone): void {
            $old = $member->phone;

            if ($old === $phone) {
                return;
            }

            $member->update(['phone' => $phone]);
            $this->audit->record('staff.phone_changed', $member, ['phone' => $old], ['phone' => $phone]);
        });
    }

    public function setActive(User $actor, User $member, bool $active): void
    {
        $this->change($actor, $member, function (User $actor, User $member) use ($active): void {
            if ($member->isActiveStaff() === $active) {
                return;
            }

            if ($active) {
                $member->forceFill(['is_active' => true])->save();
                $this->audit->record('staff.activated', $member, ['is_active' => false], ['is_active' => true]);

                return;
            }

            $this->ensureAnotherActiveOwner($member);

            $member->forceFill([
                'is_active' => false,
                'remember_token' => Str::random(60),
            ])->save();

            $ended = $this->sessions->revoke($member);
            Password::broker()->deleteToken($member);

            $tokens = ApiToken::query()
                ->where('user_id', $member->getKey())
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $invitations = StaffInvitation::query()
                ->where('invited_by', $member->getKey())
                ->whereNull('accepted_at')
                ->delete();

            $this->audit->record('staff.deactivated', $member, ['is_active' => true], ['is_active' => false], [
                'sessions_ended' => $ended,
                'api_keys_revoked' => $tokens,
                'invitations_revoked' => $invitations,
            ]);
        });
    }

    public function sendPasswordReset(User $member): void
    {
        if (! $member->isActiveStaff()) {
            throw ValidationException::withMessages([
                'password_reset' => 'Reactivate this team member before sending a password reset.',
            ]);
        }

        try {
            $status = Password::broker()->sendResetLink(['email' => $member->email]);
        } catch (TransportExceptionInterface $exception) {
            report($exception);
            Password::broker()->deleteToken($member);

            throw ValidationException::withMessages([
                'password_reset' => 'We could not send the email right now. Please try again shortly.',
            ]);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages([
                'password_reset' => $status === Password::RESET_THROTTLED
                    ? 'A reset link was sent recently. Please wait a minute before sending another.'
                    : 'We could not send a reset link to this team member.',
            ]);
        }

        $this->audit->record('staff.password_reset_sent', $member, [], [], ['email' => $member->email]);
    }
}
