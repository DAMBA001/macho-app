<x-app-layout>
    <x-slot name="header">
        @include('messaging.partials.header', ['title' => 'SMS provider', 'subtitle' => "Connect Africa's Talking and send a test message."])
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('messaging.partials.flash')
            @include('messaging.partials.provider-status', ['provider' => $status])

            <x-ui.card title="Africa's Talking" subtitle="Sandbox mode. Messages go to the Africa's Talking sandbox.">
                <form method="POST" action="{{ route('messages.provider.update') }}" class="space-y-4" autocomplete="off">
                    @csrf
                    @method('PUT')

                    <label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-800">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $active)) class="rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
                        Send SMS messages
                    </label>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="username" value="Username" />
                            <x-text-input id="username" name="username" class="mt-1 block w-full" :value="old('username', $username)" maxlength="100" />
                            <p class="macho-form-help">The sandbox username is sandbox.</p>
                            <x-input-error :messages="$errors->get('username')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="sender_id" value="Sender ID (optional)" />
                            <x-text-input id="sender_id" name="sender_id" class="mt-1 block w-full" :value="old('sender_id', $senderId)" maxlength="11" />
                            <x-input-error :messages="$errors->get('sender_id')" class="mt-2" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label for="api_key" value="API key" />
                            <x-text-input id="api_key" name="api_key" type="password" class="mt-1 block w-full" autocomplete="new-password" maxlength="255"
                                          placeholder="{{ $hasKey ? 'Saved. Leave blank to keep it.' : 'Paste your sandbox API key' }}" />
                            <p class="macho-form-help">Stored encrypted and never shown again.</p>
                            <x-input-error :messages="$errors->get('api_key')" class="mt-2" />
                        </div>
                    </div>

                    @if ($hasKey)
                        <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="clear_credentials" value="1" class="rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
                            Remove the saved API key
                        </label>
                    @endif

                    <div>
                        <x-primary-button>Save provider</x-primary-button>
                    </div>
                </form>
            </x-ui.card>

            @if ($callbackUrl)
                <x-ui.card title="Delivery reports" subtitle="Paste this URL into the SMS delivery reports setting in Africa's Talking.">
                    <input type="text" readonly value="{{ $callbackUrl }}" aria-label="Delivery report URL" class="block w-full font-mono text-xs" onclick="this.select()">
                </x-ui.card>
            @endif

            <x-ui.card title="Test message" subtitle="Send a test SMS with the saved settings.">
                <form method="POST" action="{{ route('messages.provider.test') }}" class="flex flex-wrap items-end gap-4">
                    @csrf
                    <div class="grow">
                        <x-input-label for="recipient" value="Phone number" />
                        <x-text-input id="recipient" name="recipient" type="tel" class="mt-1 block w-full" :value="old('recipient', $testRecipient)" placeholder="+256700123456" required />
                    </div>
                    <x-primary-button :disabled="$status['provider'] === null">Send test</x-primary-button>
                </form>
                <x-input-error :messages="$errors->get('recipient')" class="mt-2" />
                @if ($verifiedAt)
                    <p class="macho-form-help">Last successful test: {{ $verifiedAt->setTimezone($timezone)->format('j M Y, H:i') }} ({{ $timezone }})</p>
                @endif
                <a href="{{ route('messages.index', ['event' => 'manual']) }}" class="macho-inline-link mt-3 inline-block text-sm">View test messages</a>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
