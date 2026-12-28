<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Two-factor authentication</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                <div class="max-w-xl space-y-6">
                    <x-auth-session-status :status="session('status')" />

                    @if ($recoveryCodes)
                        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
                            <h3 class="font-semibold text-gray-900">Save your recovery codes</h3>
                            <p class="mt-1 text-sm text-gray-700">Store these somewhere safe. Each one signs you in once if you lose your device. They will not be shown again.</p>
                            <ul class="mt-3 grid grid-cols-2 gap-2 font-mono text-sm text-gray-900">
                                @foreach ($recoveryCodes as $recoveryCode)
                                    <li>{{ $recoveryCode }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($user->hasTwoFactorEnabled())
                        <div>
                            <h3 class="text-lg font-medium text-gray-900">Two-factor authentication is on</h3>
                            <p class="mt-1 text-sm text-gray-600">You need a code from your authenticator app when you log in. You have {{ $remainingCodes }} unused recovery {{ Str::plural('code', $remainingCodes) }}.</p>
                        </div>
                        <div class="flex flex-wrap gap-3">
                            <form method="POST" action="{{ route('two-factor.recovery-codes') }}">
                                @csrf
                                <x-secondary-button type="submit">Create new recovery codes</x-secondary-button>
                            </form>
                            <form method="POST" action="{{ route('two-factor.destroy') }}">
                                @csrf
                                @method('DELETE')
                                <x-danger-button>Turn off</x-danger-button>
                            </form>
                        </div>
                    @elseif ($settingUp)
                        <div>
                            <h3 class="text-lg font-medium text-gray-900">Set up your authenticator app</h3>
                            <p class="mt-1 text-sm text-gray-600">Scan this QR code with an authenticator app, or enter the setup key by hand.</p>
                        </div>
                        @if ($qrSvg)
                            <div class="inline-block rounded-lg border border-gray-200">{!! $qrSvg !!}</div>
                        @endif
                        <div>
                            <p class="text-sm font-medium text-gray-700">Setup key</p>
                            <code class="mt-1 block break-all rounded bg-gray-100 px-3 py-2 text-sm text-gray-900">{{ trim(chunk_split($user->two_factor_secret, 4, ' ')) }}</code>
                            <a href="{{ $setupUri }}" class="mt-2 inline-block text-sm text-cyan-700 underline">Open in an authenticator app on this device</a>
                        </div>
                        <form method="POST" action="{{ route('two-factor.confirm') }}" class="space-y-4">
                            @csrf
                            <div>
                                <x-input-label for="code" value="6-digit code from the app" />
                                <x-text-input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
                                              maxlength="7" class="block mt-1 w-full" required />
                                <x-input-error :messages="$errors->get('code')" class="mt-2" />
                            </div>
                            <x-primary-button>Turn on</x-primary-button>
                        </form>
                        <form method="POST" action="{{ route('two-factor.destroy') }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-sm text-gray-600 underline">Cancel setup</button>
                        </form>
                    @else
                        <div>
                            <h3 class="text-lg font-medium text-gray-900">Two-factor authentication is off</h3>
                            <p class="mt-1 text-sm text-gray-600">Add a second step to your login with a code from an authenticator app.</p>
                        </div>
                        <form method="POST" action="{{ route('two-factor.store') }}">
                            @csrf
                            <x-primary-button>Set up two-factor authentication</x-primary-button>
                        </form>
                    @endif

                    <a href="{{ route('profile.edit') }}" class="inline-block text-sm text-gray-600 underline">Back to profile</a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
