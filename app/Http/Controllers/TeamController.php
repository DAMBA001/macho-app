<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\Services\RolePermissionService;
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

    public function update(Request $request, User $member, RolePermissionService $permissions): RedirectResponse
    {
        $actor = $request->user();
        $this->authorizeMember($actor, $member);

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::enum(Role::class)],
        ]);

        abort_unless($permissions->canChangeTeamMember($actor, $member), 403);
        abort_unless($permissions->canAssignRole($actor, $validated['role']), 403);

        if ($permissions->roleOf($member) === Role::Owner && $validated['role'] !== Role::Owner->value) {
            abort_unless($this->ownerCount($actor) > 1, 422, 'This account must keep at least one owner.');
        }

        $member->update([
            'role' => $validated['role'],
        ]);

        return back()->with('success', 'Team member role updated successfully.');
    }

    public function destroy(Request $request, User $member, RolePermissionService $permissions): RedirectResponse
    {
        $actor = $request->user();
        $this->authorizeMember($actor, $member);

        abort_unless($permissions->canChangeTeamMember($actor, $member), 403);

        if ($permissions->roleOf($member) === Role::Owner) {
            abort_unless($this->ownerCount($actor) > 1, 422, 'This account must keep at least one owner.');
        }

        $member->delete();

        return back()->with('success', 'Team member removed successfully.');
    }

    private function authorizeMember(User $actor, User $member): void
    {
        abort_unless($member->account_id === $actor->account_id, 403);
    }

    private function ownerCount(User $actor): int
    {
        return User::where('account_id', $actor->account_id)
            ->where('role', Role::Owner->value)
            ->count();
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
