<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Services\Staff\StaffMemberService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TeamController extends Controller
{
    public function index(Request $request, RolePermissionService $permissions): View
    {
        $actor = $request->user();
        $permissions->ensureCanViewTeam($actor);

        $order = array_flip(RolePermissionService::roles());
        $members = User::where('account_id', $actor->account_id)
            ->orderBy('name')
            ->get()
            ->sortBy(fn (User $member) => $order[$member->role] ?? count($order))
            ->values();

        return view('team.index', [
            'members' => $members,
            'roles' => $permissions->assignableRoles($actor),
            'allRoles' => Role::cases(),
            'catalog' => $this->permissionCatalog(),
            'canManage' => $permissions->canManageTeam($actor),
            'permissions' => $permissions,
            'invitations' => StaffInvitation::query()->with('inviter')->whereNull('accepted_at')->latest()->get(),
            'timezone' => $actor->account?->timezone ?: 'UTC',
        ]);
    }

    public function store(Request $request, RolePermissionService $permissions): RedirectResponse
    {
        $actor = $request->user();
        $permissions->ensureCanManageTeam($actor);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', 'string', Rule::enum(Role::class)],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        abort_unless($permissions->canAssignRole($actor, $validated['role']), 403);

        (new User([
            'account_id' => $actor->account_id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'password' => $validated['password'],
        ]))->forceFill(['email_verified_at' => now()])->save();

        return back()->with('success', 'Team member added successfully.');
    }

    public function update(Request $request, User $member, RolePermissionService $permissions, StaffMemberService $staff): RedirectResponse
    {
        $actor = $request->user();
        $this->authorizeMember($actor, $member);

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::enum(Role::class)],
        ]);

        abort_unless($permissions->canChangeTeamMember($actor, $member), 403);
        abort_unless($permissions->canAssignRole($actor, $validated['role']), 403);

        $staff->change($actor, $member, function (User $actor, User $member) use ($permissions, $staff, $validated): void {
            abort_unless($permissions->canAssignRole($actor, $validated['role']), 403);

            if ($validated['role'] !== Role::Owner->value) {
                $staff->ensureAnotherActiveOwner($member);
            }

            $member->update([
                'role' => $validated['role'],
            ]);
        });

        return back()->with('success', 'Team member role updated successfully.');
    }

    public function destroy(Request $request, User $member, RolePermissionService $permissions, StaffMemberService $staff): RedirectResponse
    {
        $actor = $request->user();
        $this->authorizeMember($actor, $member);

        abort_unless($permissions->canChangeTeamMember($actor, $member), 403);

        $staff->change($actor, $member, function (User $actor, User $member) use ($staff): void {
            $staff->ensureAnotherActiveOwner($member);
            $member->delete();
        });

        return back()->with('success', 'Team member removed successfully.');
    }

    private function authorizeMember(User $actor, User $member): void
    {
        abort_unless($member->account_id === $actor->account_id, 403);
    }

    /** @return array<string, list<Permission>> */
    private function permissionCatalog(): array
    {
        $catalog = [];

        foreach (Permission::cases() as $permission) {
            $catalog[explode('.', $permission->value)[0]][] = $permission;
        }

        return $catalog;
    }
}
