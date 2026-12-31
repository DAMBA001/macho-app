<x-guest-layout>
    <h2 class="text-xl font-black text-slate-950">Join {{ $workspace }}</h2>
    <p class="mt-2 text-sm text-slate-600">
        You were invited as <span class="font-semibold">{{ ucfirst($invitation->role) }}</span>.
        This invitation expires {{ $invitation->expires_at->setTimezone($timezone)->format('Y-m-d H:i T') }}.
    </p>

    <form method="POST" action="{{ route('staff.invitations.accept', ['token' => $token]) }}" class="mt-5 space-y-4">
        @csrf

        <div>
            <x-input-label for="email" value="Email" />
            <x-text-input id="email" class="mt-1 block w-full bg-slate-50" type="email" :value="$invitation->email" readonly autocomplete="username" />
        </div>

        <div>
            <x-input-label for="name" value="Name" />
            <x-text-input id="name" class="mt-1 block w-full" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="phone" value="Phone (optional)" />
            <x-text-input id="phone" class="mt-1 block w-full" type="tel" name="phone" :value="old('phone')" maxlength="32" autocomplete="tel" />
            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password" value="Password" />
            <x-text-input id="password" class="mt-1 block w-full" type="password" name="password" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password_confirmation" value="Confirm password" />
            <x-text-input id="password_confirmation" class="mt-1 block w-full" type="password" name="password_confirmation" required autocomplete="new-password" />
        </div>

        <x-primary-button class="w-full">Accept invitation</x-primary-button>
    </form>
</x-guest-layout>
