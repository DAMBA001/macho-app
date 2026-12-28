<?php

namespace App\Http\Controllers\Staff;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Services\Staff\StaffMemberService;
use App\Services\Staff\StaffPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class StaffMemberController extends Controller
{
    public function __construct(
        private readonly RolePermissionService $permissions,
        private readonly StaffMemberService $staff,
    ) {}

    public function show(Request $request, User $member): View
    {
        $this->authorizeMember($request, $member);

        return view('staff.member', [
            'member' => $member,
            'lastOwner' => $member->isActiveStaff()
                && $this->permissions->roleOf($member) === Role::Owner
                && ! User::query()->where('account_id', $member->account_id)->where('role', Role::Owner->value)
                    ->where('is_active', true)->whereKeyNot($member->getKey())->exists(),
            'timezone' => $request->user()->account->timezone ?: 'UTC',
        ]);
    }

    public function update(Request $request, User $member, StaffPhone $phones): RedirectResponse
    {
        $actor = $this->authorizeMember($request, $member);
        $country = $actor->account->country_code;

        $validated = $request->validate(['phone' => $phones->rules($country)]);

        $this->staff->updatePhone($actor, $member, $phones->normalize($validated['phone'] ?? null, $country));

        return redirect()->route('team.members.show', $member)->with('success', 'Phone number saved.');
    }

    public function status(Request $request, User $member): RedirectResponse
    {
        $actor = $this->authorizeMember($request, $member);
        $request->validate(['is_active' => ['required', 'boolean']]);
        $active = $request->boolean('is_active');

        $this->staff->setActive($actor, $member, $active);

        if (! $active && $actor->is($member)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('status', 'Your access was deactivated.');
        }

        return redirect()->route('team.members.show', $member)->with(
            'success',
            $active ? "{$member->name} is active again." : "{$member->name} was deactivated and signed out.",
        );
    }

    public function passwordReset(Request $request, User $member): RedirectResponse
    {
        $this->authorizeMember($request, $member);
        $this->staff->sendPasswordReset($member);

        return redirect()->route('team.members.show', $member)->with('success', "A password reset link was sent to {$member->email}.");
    }

    private function authorizeMember(Request $request, User $member): User
    {
        $actor = $request->user();
        abort_unless($this->permissions->canChangeTeamMember($actor, $member), 403);

        return $actor;
    }
}
