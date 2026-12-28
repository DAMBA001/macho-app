<x-app-layout>
    <x-slot name="header">
        <div>
            <a href="{{ route('team.index') }}" class="macho-section-title text-cyan-300 hover:underline">Back to team</a>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $member->name }}</h2>
            <p class="mt-2 text-sm">{{ $member->email }}</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
            @if (session('success'))
                <x-ui.alert-banner role="status">{{ session('success') }}</x-ui.alert-banner>
            @endif

            @foreach (['is_active', 'password_reset'] as $field)
                @error($field)
                    <x-ui.alert-banner tone="error" role="alert">{{ $message }}</x-ui.alert-banner>
                @enderror
            @endforeach

            <x-ui.card title="Contact details">
                <div class="mb-5 flex flex-wrap items-center gap-3 text-sm text-slate-600">
                    <x-ui.role-badge :role="$member->role" />
                    <x-ui.status-badge :status="$member->isActiveStaff() ? 'active' : 'inactive'" />
                    <span>Last login: {{ $member->last_login_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i') ?? 'Never' }}</span>
                </div>

                <form method="POST" action="{{ route('team.members.update', $member) }}">
                    @csrf
                    @method('PATCH')
                    <label for="phone" class="block text-sm font-medium text-gray-700">Phone</label>
                    <div class="mt-1 flex flex-col gap-3 sm:flex-row">
                        <input id="phone" type="tel" name="phone" value="{{ old('phone', $member->phone) }}" maxlength="32"
                               placeholder="+256700123456" class="block w-full border-gray-300 rounded-md shadow-sm">
                        <button type="submit" class="macho-primary-action shrink-0">Save phone</button>
                    </div>
                    @error('phone')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </form>
            </x-ui.card>

            <x-ui.card title="Access" subtitle="Deactivating signs this person out everywhere and stops them from signing in.">
                <form method="POST" action="{{ route('team.members.status', $member) }}" class="flex items-center gap-3">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="is_active" value="{{ $member->isActiveStaff() ? 0 : 1 }}">
                    <button type="submit" role="switch" aria-checked="{{ $member->isActiveStaff() ? 'true' : 'false' }}"
                            aria-label="Active access"
                            @disabled($lastOwner)
                            @class([
                                'relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition',
                                'bg-emerald-600' => $member->isActiveStaff(),
                                'bg-slate-300' => ! $member->isActiveStaff(),
                            ])>
                        <span @class([
                            'inline-block h-5 w-5 rounded-full bg-white shadow transition',
                            'translate-x-6' => $member->isActiveStaff(),
                            'translate-x-1' => ! $member->isActiveStaff(),
                        ])></span>
                    </button>
                    <span class="text-sm font-semibold text-slate-800">{{ $member->isActiveStaff() ? 'Active' : 'Inactive' }}</span>
                </form>
                @if ($lastOwner)
                    <p class="mt-3 text-sm text-slate-500">This account must keep at least one active owner.</p>
                @endif
            </x-ui.card>

            <x-ui.card title="Password" subtitle="Email a link so this person can choose a new password.">
                @if ($member->isActiveStaff())
                    <form method="POST" action="{{ route('team.members.password-reset', $member) }}">
                        @csrf
                        <button type="submit" class="macho-secondary-action">Send password reset link</button>
                    </form>
                @else
                    <p class="text-sm text-slate-500">Reactivate this team member to send a password reset link.</p>
                @endif
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
