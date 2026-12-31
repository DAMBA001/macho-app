<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\StaffInvitation;
use App\Models\User;

/**
 * Answers the monitoring screens' access questions from the shared
 * Role and Permission catalog.
 */
class RolePermissionService
{
    /** @return list<string> */
    public static function roles(): array
    {
        return array_column(Role::cases(), 'value');
    }

    public function roleOf(User $user): ?Role
    {
        return Role::tryFrom((string) $user->role);
    }

    public function canViewTeam(User $user): bool
    {
        return $user->hasPermission(Permission::StaffView);
    }

    public function canManageTeam(User $user): bool
    {
        return $user->hasPermission(Permission::StaffManage);
    }

    public function canManageBilling(User $user): bool
    {
        return $user->hasPermission(Permission::PlatformBillingManage);
    }

    public function canManageOperationalData(User $user): bool
    {
        return $user->hasPermission(Permission::RoutersManage);
    }

    public function canRunOperationalActions(User $user): bool
    {
        return $user->hasPermission(Permission::RoutersOperate);
    }

    public function canReadOperationalData(User $user): bool
    {
        return $user->hasPermission(Permission::RoutersView);
    }

    /**
     * An actor may only hand out roles whose permissions they hold themselves.
     */
    public function canAssignRole(User $actor, Role|string $role): bool
    {
        $role = $role instanceof Role ? $role : Role::tryFrom($role);

        if ($role === null || ! $this->canManageTeam($actor)) {
            return false;
        }

        foreach ($role->permissions() as $permission) {
            if (! $actor->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<Role> */
    public function assignableRoles(User $actor): array
    {
        return array_values(array_filter(Role::cases(), fn (Role $role) => $this->canAssignRole($actor, $role)));
    }

    public function canChangeTeamMember(User $actor, User $member): bool
    {
        if (! $this->canManageTeam($actor)) {
            return false;
        }

        if ($actor->account_id === null || (int) $actor->account_id !== (int) $member->account_id) {
            return false;
        }

        $memberRole = $this->roleOf($member);

        return $memberRole === null || $this->canAssignRole($actor, $memberRole);
    }

    public function canManageInvitation(User $actor, StaffInvitation $invitation): bool
    {
        if ($actor->account_id === null || (int) $actor->account_id !== (int) $invitation->account_id) {
            return false;
        }

        return $this->canAssignRole($actor, (string) $invitation->role);
    }

    public function ensureCanViewTeam(User $user): void
    {
        abort_unless($this->canViewTeam($user), 403);
    }

    public function ensureCanManageTeam(User $user): void
    {
        abort_unless($this->canManageTeam($user), 403);
    }

    public function ensureCanManageBilling(User $user): void
    {
        abort_unless($this->canManageBilling($user), 403);
    }

    public function ensureCanManageOperationalData(User $user): void
    {
        abort_unless($this->canManageOperationalData($user), 403);
    }

    public function ensureCanRunOperationalActions(User $user): void
    {
        abort_unless($this->canRunOperationalActions($user), 403);
    }

    public function ensureCanReadOperationalData(User $user): void
    {
        abort_unless($this->canReadOperationalData($user), 403);
    }
}
