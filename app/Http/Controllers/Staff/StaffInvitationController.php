<?php

namespace App\Http\Controllers\Staff;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\StaffInvitation;
use App\Services\RolePermissionService;
use App\Services\Staff\StaffInvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StaffInvitationController extends Controller
{
    public function __construct(
        private readonly RolePermissionService $permissions,
        private readonly StaffInvitationService $invitations,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();

        if (is_string($request->input('invite_email'))) {
            $request->merge(['invite_email' => Str::lower(trim($request->input('invite_email')))]);
        }

        $validated = $request->validate([
            'invite_email' => ['required', 'string', 'email', 'max:255'],
            'invite_role' => ['required', 'string', Rule::enum(Role::class)],
        ], [], ['invite_email' => 'email', 'invite_role' => 'role']);

        abort_unless($this->permissions->canAssignRole($actor, $validated['invite_role']), 403);

        $sent = $this->invitations->invite($actor, $validated['invite_email'], $validated['invite_role']);

        return $this->delivered($sent, $validated['invite_email']);
    }

    public function resend(Request $request, StaffInvitation $invitation): RedirectResponse
    {
        abort_unless($this->permissions->canManageInvitation($request->user(), $invitation), 403);

        return $this->delivered($this->invitations->resend($request->user(), $invitation), $invitation->email, 'A new invitation link was sent to');
    }

    public function destroy(Request $request, StaffInvitation $invitation): RedirectResponse
    {
        abort_unless($this->permissions->canManageInvitation($request->user(), $invitation), 403);

        $this->invitations->revoke($invitation);

        return redirect()->route('team.index')->with('success', "The invitation for {$invitation->email} was revoked.");
    }

    private function delivered(bool $sent, string $email, string $prefix = 'An invitation was sent to'): RedirectResponse
    {
        return $sent
            ? redirect()->route('team.index')->with('success', "{$prefix} {$email}.")
            : redirect()->route('team.index')->with('error', "The invitation for {$email} was saved, but the email could not be sent. Try resending it shortly.");
    }
}
