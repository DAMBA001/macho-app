@php
    $fields = [
        'client_id' => ['Client ID', 'The iOtec API client ID.'],
        'client_secret' => ['Client secret', 'The iOtec API client secret.'],
        'wallet_id' => ['Wallet ID', 'The ID of your iOtec sandbox wallet.'],
        'callback_secret' => ['Callback secret', 'At least 16 characters. Callbacks are refused until this is set.'],
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Billing</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Payment gateway</h2>
                <p class="mt-2 text-sm">Connect an iOtec sandbox wallet for mobile money payments.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('payments.index') }}" class="macho-dark-action">All payments</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('payments.partials.flash')

            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }} Enter the credentials again.</x-ui.alert-banner>
            @endif

            <x-ui.card title="Current gateway">
                <p class="text-sm text-slate-700">
                    @switch($settings['active_provider'])
                        @case('iotec')
                            iOtec sandbox, using {{ $settings['source'] === 'account' ? 'credentials saved for this workspace' : 'credentials from the server environment' }}.
                            @break
                        @case('simulator')
                            Simulator. No iOtec credentials are configured, so mobile money payments are simulated.
                            @break
                        @case(null)
                            No gateway is active.
                            @break
                        @default
                            {{ ucfirst($settings['active_provider']) }}
                    @endswitch
                </p>
            </x-ui.card>

            <form method="POST" action="{{ route('payments.gateway.update') }}" class="space-y-6" autocomplete="off">
                @csrf
                @method('PUT')

                <x-ui.card title="iOtec sandbox" subtitle="Stored credentials are encrypted and are never shown again. Leave a field blank to keep its saved value.">
                    <div class="space-y-4">
                        <input type="hidden" name="enabled" value="0">
                        <label class="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="enabled" value="1" class="rounded border-slate-300" @checked(old('enabled', $settings['enabled']))>
                            Accept mobile money payments
                        </label>

                        @foreach ($fields as $field => [$title, $help])
                            <div>
                                <x-input-label :for="$field" :value="$title" />
                                <x-text-input :id="$field" :name="$field" type="password" class="mt-1 block w-full" autocomplete="new-password"
                                    :placeholder="$settings['stored'][$field] ? 'Saved. Leave blank to keep.' : ''" />
                                <p class="macho-form-help">{{ $help }}</p>
                                <x-input-error :messages="$errors->get($field)" class="mt-2" />
                            </div>
                        @endforeach

                        @if (in_array(true, $settings['stored'], true))
                            <label class="flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="clear_credentials" value="1" class="rounded border-slate-300">
                                Remove the saved credentials
                            </label>
                        @endif
                    </div>
                </x-ui.card>

                <div class="flex justify-end">
                    <x-primary-button>Save gateway settings</x-primary-button>
                </div>
            </form>

            <x-ui.card title="Callbacks">
                @if ($settings['callback_url'])
                    <p class="text-sm text-slate-700">Add this URL as a Collection callback in your iOtec wallet settings:</p>
                    <p class="mt-2 break-all rounded bg-slate-50 p-3 font-mono text-xs text-slate-900">{{ $settings['callback_url'] }}</p>
                    <p class="mt-3 text-sm text-slate-700">Add a security header named <span class="font-mono">{{ $callbackHeader }}</span> with the callback secret as its value.</p>
                    @unless ($settings['callbacks_enabled'])
                        <x-ui.alert-banner tone="warning" class="mt-3">Callbacks are refused until a callback secret is configured. Pending payments are still checked automatically.</x-ui.alert-banner>
                    @endunless
                @else
                    <p class="text-sm text-slate-500">Save these settings to get your callback URL.</p>
                @endif
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
