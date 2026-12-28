<x-ui.table-shell title="Invitations" subtitle="Invite someone by email so they can choose their own password.">
    @if ($canManage)
        <form method="POST" action="{{ route('team.invitations.store') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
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

            <div class="flex items-end sm:col-span-2 sm:justify-end xl:col-span-1">
                <button type="submit" class="macho-primary-action w-full sm:w-auto xl:w-full">Send invitation</button>
            </div>
        </form>
    @endif

    @if ($invitations->isEmpty())
        <p class="mt-5 text-sm text-slate-500">No open invitations.</p>
    @else
        <ul class="mt-5 divide-y divide-slate-200 rounded-2xl border border-slate-200">
            @foreach ($invitations as $invitation)
                @php($usable = $invitation->inviter && $permissions->canManageInvitation($invitation->inviter, $invitation))
                <li class="flex flex-col gap-3 p-4 xl:flex-row xl:items-center xl:justify-between">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <p class="break-all text-sm font-semibold text-gray-900">{{ $invitation->email }}</p>
                            <x-ui.role-badge :role="$invitation->role" />
                            @if ($invitation->isExpired())
                                <x-ui.status-badge status="expired" />
                            @elseif (! $usable)
                                <x-ui.status-badge status="warning">Needs resending</x-ui.status-badge>
                            @else
                                <x-ui.status-badge status="pending" />
                            @endif
                        </div>
                        <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
                            <span>Expires {{ $invitation->expires_at->setTimezone($timezone)->format('Y-m-d H:i') }}</span>
                            <span>Invited by {{ $invitation->inviter?->name ?? '—' }}</span>
                        </p>
                    </div>
                    @if ($permissions->canManageInvitation(auth()->user(), $invitation))
                        <div class="flex flex-wrap items-center gap-2 xl:shrink-0">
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
                </li>
            @endforeach
        </ul>
    @endif
</x-ui.table-shell>
