<x-guest-layout>
    <div x-data="{ recovery: @js($errors->has('recovery_code')) }">
        <h2 class="text-lg font-semibold text-gray-900">Two-factor verification</h2>
        <p class="mt-1 mb-4 text-sm text-gray-600" x-show="! recovery">Enter the 6-digit code from your authenticator app.</p>
        <p class="mt-1 mb-4 text-sm text-gray-600" x-show="recovery">Enter one of your recovery codes. Each code works once.</p>

        <form method="POST" action="{{ route('two-factor.challenge') }}">
            @csrf

            <div x-show="! recovery">
                <x-input-label for="code" value="Authentication code" />
                <x-text-input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
                              maxlength="7" class="block mt-1 w-full" autofocus x-bind:disabled="recovery" />
                <x-input-error :messages="$errors->get('code')" class="mt-2" />
            </div>

            <div x-show="recovery">
                <x-input-label for="recovery_code" value="Recovery code" />
                <x-text-input id="recovery_code" name="recovery_code" type="text" autocomplete="off"
                              class="block mt-1 w-full" x-ref="recoveryInput" x-bind:disabled="! recovery" />
                <x-input-error :messages="$errors->get('recovery_code')" class="mt-2" />
            </div>

            <div class="mt-4 flex flex-col-reverse items-stretch gap-3 sm:flex-row sm:items-center sm:justify-between">
                <button type="button" class="text-sm text-slate-600 underline hover:text-slate-900"
                        x-on:click="recovery = ! recovery; $nextTick(() => recovery && $refs.recoveryInput.focus())"
                        x-text="recovery ? 'Use an authentication code' : 'Use a recovery code'">Use a recovery code</button>
                <x-primary-button>Verify</x-primary-button>
            </div>
        </form>

        <form method="POST" action="{{ route('two-factor.challenge.cancel') }}" class="mt-4">
            @csrf
            @method('DELETE')
            <button type="submit" class="text-sm text-slate-500 underline hover:text-slate-800">Back to log in</button>
        </form>
    </div>
</x-guest-layout>
