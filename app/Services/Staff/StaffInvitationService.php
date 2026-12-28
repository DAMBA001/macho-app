<?php

namespace App\Services\Staff;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\Account;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Services\Security\PlatformMail;
use App\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffInvitationService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly RolePermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly PlatformMail $mail,
    ) {}

    /**
     * Create an invitation and email it. Returns whether the email was sent.
     */
    public function invite(User $actor, string $email, string $role): bool
    {
        $email = Str::lower(trim($email));
        $token = $this->newToken();

        $invitation = DB::transaction(function () use ($actor, $email, $role, $token): StaffInvitation {
            $this->lockAccount();

            if (User::query()->where('email', $email)->exists()) {
                throw ValidationException::withMessages(['invite_email' => 'A user with this email already exists.']);
            }

            $open = StaffInvitation::query()->whereNull('accepted_at');

            if ((clone $open)->where('email', $email)->exists()) {
                throw ValidationException::withMessages(['invite_email' => 'This email already has an invitation. Resend it instead.']);
            }

            if ($open->count() >= (int) config('staff.invitations.max_pending')) {
                throw ValidationException::withMessages(['invite_email' => 'Revoke an unused invitation before sending another.']);
            }

            $invitation = StaffInvitation::query()->create([
                'invited_by' => $actor->getKey(),
                'email' => $email,
                'role' => $role,
                'token_hash' => StaffInvitation::hashToken($token),
                'expires_at' => $this->expiry(),
            ]);

            $this->audit->record('staff.invitation_sent', $invitation, [], $this->summary($invitation));

            return $invitation;
        });

        return $this->deliver($invitation, $actor, $token);
    }

    /**
     * Replace the link and extend the expiry. Returns whether the email was sent.
     */
    public function resend(User $actor, StaffInvitation $invitation): bool
    {
        $token = $this->newToken();

        $invitation = DB::transaction(function () use ($actor, $invitation, $token): StaffInvitation {
            $current = $this->lockOpen($invitation);
            abort_unless($this->permissions->canManageInvitation($actor->fresh(), $current), 403);

            if (User::query()->where('email', $current->email)->exists()) {
                throw ValidationException::withMessages(['invitation' => 'A user with this email already exists. Revoke this invitation.']);
            }

            $old = $this->summary($current);

            $current->update([
                'invited_by' => $actor->getKey(),
                'token_hash' => StaffInvitation::hashToken($token),
                'expires_at' => $this->expiry(),
            ]);

            $this->audit->record('staff.invitation_resent', $current, $old, $this->summary($current));

            return $current;
        });

        return $this->deliver($invitation, $actor, $token);
    }

    public function revoke(StaffInvitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $current = $this->lockOpen($invitation);
            $this->audit->record('staff.invitation_revoked', $current, $this->summary($current));
            $current->delete();
        });
    }

    /**
     * Find the account an invitation link belongs to.
     */
    public function accountIdFor(string $token): ?int
    {
        $accountId = $this->tenant->acrossAccounts(
            fn () => StaffInvitation::query()->where('token_hash', StaffInvitation::hashToken($token))->value('account_id')
        );

        return $accountId === null ? null : (int) $accountId;
    }

    /**
     * The usable invitation for this link in the active account.
     */
    public function find(string $token): ?StaffInvitation
    {
        $invitation = StaffInvitation::query()->where('token_hash', StaffInvitation::hashToken($token))->first();

        return $invitation && $this->usable($invitation) ? $invitation : null;
    }

    /**
     * Accept an invitation once and create its verified user.
     *
     * @param  array{name: string, password: string, phone?: ?string}  $details
     */
    public function accept(string $token, array $details): ?User
    {
        try {
            return DB::transaction(function () use ($token, $details): ?User {
                $this->lockAccount();

                $invitation = StaffInvitation::query()
                    ->where('token_hash', StaffInvitation::hashToken($token))
                    ->lockForUpdate()
                    ->first();

                if (! $invitation || ! $this->usable($invitation)) {
                    return null;
                }

                $user = new User([
                    'account_id' => $this->tenant->require(),
                    'name' => $details['name'],
                    'email' => $invitation->email,
                    'role' => $invitation->role,
                    'phone' => $details['phone'] ?? null,
                    'password' => $details['password'],
                ]);
                $user->forceFill(['email_verified_at' => now(), 'is_active' => true])->save();

                $invitation->update(['accepted_at' => now()]);

                $this->audit->record('staff.invitation_accepted', $user, [], [
                    'email' => $user->email,
                    'role' => $user->role,
                ], [
                    'invitation_id' => $invitation->getKey(),
                    'invited_by' => $invitation->invited_by,
                ], AuditSource::User);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function usable(StaffInvitation $invitation): bool
    {
        if (! $invitation->isPending()) {
            return false;
        }

        $inviter = $invitation->invited_by ? User::query()->find($invitation->invited_by) : null;

        return $inviter !== null
            && $this->permissions->canManageInvitation($inviter, $invitation)
            && ! User::query()->where('email', $invitation->email)->exists();
    }

    private function lockAccount(): void
    {
        Account::query()->whereKey($this->tenant->require())->lockForUpdate()->firstOrFail();
    }

    private function lockOpen(StaffInvitation $invitation): StaffInvitation
    {
        $this->lockAccount();

        $current = StaffInvitation::query()->whereKey($invitation->getKey())->lockForUpdate()->first();

        if (! $current || $current->isAccepted()) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer open.']);
        }

        return $current;
    }

    private function deliver(StaffInvitation $invitation, User $actor, string $token): bool
    {
        $account = $this->tenant->account();
        $workspace = $this->plain($account->brand_name ?: $account->company_name);
        $inviter = $this->plain($actor->name);
        $hours = (int) config('staff.invitations.expires_hours');

        $message = $this->mail->message("You're invited to join {$workspace}")
            ->greeting('Hello,')
            ->line("{$inviter} invited you to join {$workspace} as {$invitation->role}.")
            ->action('Accept invitation', route('staff.invitations.show', ['token' => $token]))
            ->line("This link expires in {$hours} hours and works once.")
            ->line('If you were not expecting this invitation, you can ignore this email.');

        return $this->mail->attempt(fn () => $this->mail->send($invitation->email, $message));
    }

    /**
     * Keep workspace names from adding links to the email body.
     */
    private function plain(?string $text): string
    {
        return trim(preg_replace('/[\[\]()<>*_`#\\\\]+/', ' ', (string) $text));
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function expiry(): DateTimeInterface
    {
        return now()->addHours(max(1, (int) config('staff.invitations.expires_hours')));
    }

    /** @return array<string, mixed> */
    private function summary(StaffInvitation $invitation): array
    {
        return [
            'email' => $invitation->email,
            'role' => $invitation->role,
            'invited_by' => $invitation->invited_by,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ];
    }
}
