<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Access control</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Team</h2>
            <p class="mt-2 text-sm">Manage users who can access this account.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner role="status">{{ session('success') }}</x-ui.alert-banner>
            @endif

            @if (session('error'))
                <x-ui.alert-banner tone="error" role="alert">{{ session('error') }}</x-ui.alert-banner>
            @endif

            @error('invitation')
                <x-ui.alert-banner tone="error" role="alert">{{ $message }}</x-ui.alert-banner>
            @enderror

            @if ($canManage)
            <div class="macho-card">
                <div class="p-6">
                    <h3 class="text-lg font-black text-slate-950">Add Team Member</h3>

                    <form method="POST" action="{{ route('team.store') }}" class="mt-5 grid grid-cols-1 md:grid-cols-5 gap-4">
                        @csrf

                        <div>
                            <label for="name" class="block text-sm font-medium text-gray-700">Name</label>
                            <input id="name" name="name" value="{{ old('name') }}" required
                                   class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            @error('name')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="email" class="block text-sm font-medium text-gray-700">Email</label>
                            <input id="email" type="email" name="email" value="{{ old('email') }}" required
                                   class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            @error('email')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="role" class="block text-sm font-medium text-gray-700">Role</label>
                            <select id="role" name="role" required
                                    class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                                @foreach ($roles as $role)
                                    <option value="{{ $role->value }}" @selected(old('role', \App\Enums\Role::Technician->value) === $role->value)>
                                        {{ ucfirst($role->value) }}
                                    </option>
                                @endforeach
                            </select>
                            @error('role')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password" class="block text-sm font-medium text-gray-700">Temporary Password</label>
                            <input id="password" type="password" name="password" required
                                   class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            @error('password')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="flex items-end">
                            <button type="submit"
                                    class="macho-primary-action w-full">
                                Add Member
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            @endif

            @include('staff.partials.invitations')

            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    <h3 class="text-lg font-black text-slate-950">Current Team</h3>

                    <div class="macho-table mt-4 overflow-x-auto">
                        <table class="w-full whitespace-nowrap text-sm">
                            <thead>
                            <tr class="border-b">
                                <th class="text-left py-3">Name</th>
                                <th class="text-left py-3">Contact</th>
                                <th class="text-left py-3">Role</th>
                                <th class="text-left py-3">Status</th>
                                <th class="text-left py-3">Last Login</th>
                                <th class="py-3 !text-right">Actions</th>
                            </tr>
                            </thead>

                            <tbody>
                            @foreach ($members as $member)
                                <tr class="border-b">
                                    <td class="py-3 font-semibold text-gray-900">{{ $member->name }}</td>
                                    <td class="py-3">
                                        {{ $member->email }}
                                        <span class="block text-xs text-gray-500">{{ $member->phone ?: 'No phone' }}</span>
                                    </td>
                                    <td class="py-3">
                                        <x-ui.role-badge :role="$member->role" class="whitespace-nowrap" />
                                    </td>
                                    <td class="py-3">
                                        <x-ui.status-badge :status="$member->isActiveStaff() ? 'active' : 'inactive'" />
                                    </td>
                                    <td class="py-3">
                                        {{ $member->last_login_at?->diffForHumans() ?? 'Never' }}
                                        <span class="block text-xs text-gray-500">Added {{ $member->created_at?->copy()->setTimezone($timezone)->format('Y-m-d') }}</span>
                                    </td>
                                    <td class="py-3">
                                        @if ($permissions->canChangeTeamMember(auth()->user(), $member))
                                            <div class="flex items-center justify-end gap-2">
                                                <a href="{{ route('team.members.show', $member) }}"
                                                   class="macho-secondary-action px-3 py-2 text-xs"
                                                   aria-label="Manage {{ $member->name }}">Manage</a>

                                                <form method="POST" action="{{ route('team.update', $member) }}" class="flex gap-2">
                                                    @csrf
                                                    @method('PATCH')

                                                    <select name="role" class="w-32 shrink-0 border-gray-300 rounded-md text-xs">
                                                        @foreach ($roles as $role)
                                                            <option value="{{ $role->value }}" @selected($member->role === $role->value)>
                                                                {{ ucfirst($role->value) }}
                                                            </option>
                                                        @endforeach
                                                    </select>

                                                    <button type="submit"
                                                            class="macho-secondary-action px-3 py-2 text-xs">
                                                        Update
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('team.destroy', $member) }}">
                                                    @csrf
                                                    @method('DELETE')

                                                    <button type="submit"
                                                            class="rounded-lg bg-red-100 px-3 py-2 text-xs font-bold text-red-800 hover:bg-red-200">
                                                        Remove
                                                    </button>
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
                </div>
            </div>
            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    <div class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3" data-permission="revenue.view">
                        <p class="text-sm font-bold text-emerald-900">Revenue figures</p>
                        <p class="mt-1 text-sm text-emerald-900">
                            Only these roles can see revenue totals:
                            {{ collect($allRoles)->filter(fn ($role) => $role->allows(\App\Enums\Permission::RevenueView))->map(fn ($role) => ucfirst($role->value))->join(', ', ' and ') }}.
                            Other roles that can view payments do not see revenue figures.
                        </p>
                    </div>

                    <details>
                    <summary class="cursor-pointer text-lg font-black text-slate-950">Role permissions</summary>
                    <p class="mt-1 text-sm text-gray-600">What each role is allowed to do in this account.</p>

                    <div class="macho-table mt-4 overflow-x-auto">
                        <table class="w-full whitespace-nowrap text-sm">
                            <thead>
                            <tr class="border-b">
                                <th class="text-left py-3 pr-4">Permission</th>
                                @foreach ($allRoles as $role)
                                    <th class="text-center py-3 px-2">{{ ucfirst($role->value) }}</th>
                                @endforeach
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($catalog as $group => $groupPermissions)
                                <tr class="bg-slate-50">
                                    <td colspan="{{ count($allRoles) + 1 }}" class="py-2 text-xs font-bold uppercase tracking-wide text-slate-500">
                                        {{ ucfirst(str_replace('_', ' ', $group)) }}
                                    </td>
                                </tr>
                                @foreach ($groupPermissions as $permission)
                                    @php($isRevenue = $permission === \App\Enums\Permission::RevenueView)
                                    <tr @class(['border-b', 'bg-emerald-50' => $isRevenue]) data-permission="{{ $permission->value }}">
                                        <td class="py-2 pr-4 text-gray-800">
                                            @if ($isRevenue)
                                                <span class="font-bold">View revenue figures</span>
                                                <span class="block text-xs text-gray-600">Revenue totals across the account (revenue.view)</span>
                                            @else
                                                {{ ucfirst(str_replace('_', ' ', explode('.', $permission->value)[1])) }}
                                            @endif
                                        </td>
                                        @foreach ($allRoles as $role)
                                            <td class="py-2 px-2 text-center">
                                                @if ($role->allows($permission))
                                                    <span class="font-bold text-green-700" aria-label="Allowed">&#10003;</span>
                                                @else
                                                    <span class="text-gray-300" aria-label="Not allowed">&ndash;</span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    </details>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
