<x-ui.table-shell title="Invitations" subtitle="Invite someone by email so they can choose their own password.">
    @if ($canManage)
        <form method="POST" action="{{ route('team.invitations.store') }}" class="grid grid-cols-1 gap-4 md:grid-cols-3">
            @csrf

            <div>
                <label for="invite_email" class="block text-sm font-medium text-gray-700">Invite by email</label>
                <input id="invite_email" type="email" name="invite_email" value="{{ old('invite_email') }}" required
                       class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                @error('invite_email')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="invite_role" class="block text-sm font-medium text-gray-700">Invitation role</label>
                <select id="invite_role" name="invite_role" required class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected(old('invite_role', \App\Enums\Role::Technician->value) === $role->value)>
                            {{ ucfirst($role->value) }}
                        </option>
                    @endforeach
                </select>
                @error('invite_role')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex items-end">
                <button type="submit" class="macho-primary-action w-full">Send invitation</button>
            </div>
        </form>
    @endif

    @if ($invitations->isEmpty())
        <p class="mt-5 text-sm text-slate-500">No open invitations.</p>
    @else
        <div class="macho-table mt-5 overflow-x-auto">
            <table class="w-full whitespace-nowrap text-sm">
                <thead>
                    <tr class="border-b">
                        <th class="text-left py-3">Email</th>
                        <th class="text-left py-3">Role</th>
                        <th class="text-left py-3">Status</th>
                        <th class="text-left py-3">Expires</th>
                        <th class="text-left py-3">Invited by</th>
                        <th class="py-3 !text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invitations as $invitation)
                        @php($usable = $invitation->inviter && $permissions->canManageInvitation($invitation->inviter, $invitation))
                        <tr class="border-b">
                            <td class="py-3 font-semibold text-gray-900">{{ $invitation->email }}</td>
                            <td class="py-3"><x-ui.role-badge :role="$invitation->role" /></td>
                            <td class="py-3">
                                @if ($invitation->isExpired())
                                    <x-ui.status-badge status="expired" />
                                @elseif (! $usable)
                                    <x-ui.status-badge status="warning">Needs resending</x-ui.status-badge>
                                @else
                                    <x-ui.status-badge status="pending" />
                                @endif
                            </td>
                            <td class="py-3">{{ $invitation->expires_at->setTimezone($timezone)->format('Y-m-d H:i') }}</td>
                            <td class="py-3">{{ $invitation->inviter?->name ?? '—' }}</td>
                            <td class="py-3">
                                @if ($permissions->canManageInvitation(auth()->user(), $invitation))
                                    <div class="flex items-center justify-end gap-2">
                                        <form method="POST" action="{{ route('team.invitations.resend', $invitation) }}">
                                            @csrf
                                            <button type="submit" class="macho-secondary-action px-3 py-2 text-xs">Resend</button>
                                        </form>
                                        <form method="POST" action="{{ route('team.invitations.destroy', $invitation) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="rounded-lg bg-red-100 px-3 py-2 text-xs font-bold text-red-800 hover:bg-red-200">Revoke</button>
                                        </form>
                                    </div>
                                @else
                                    <span class="text-xs text-gray-500">Protected</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-ui.table-shell>
