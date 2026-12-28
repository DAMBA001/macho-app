<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">API and webhooks</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Create API token</h2>
                <p class="mt-2 text-sm">Tokens can only read data. Changes are still made in the console.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('developer.index') }}" class="macho-dark-action">Back</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <form method="POST" action="{{ route('developer.tokens.store') }}" class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @csrf

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">Check the highlighted fields and try again.</x-ui.alert-banner>
            @endif

            <x-ui.card title="Token">
                <div class="space-y-5">
                    <div>
                        <x-input-label for="name" value="Name" />
                        <x-text-input id="name" name="name" class="mt-1 block w-full" maxlength="100" required
                            :value="is_string(old('name')) ? old('name') : ''" placeholder="Accounting sync" />
                        <p class="macho-form-help">Name the system that will use this token.</p>
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>

                    @include('developer.partials.choices', ['name' => 'abilities', 'legend' => 'Access', 'options' => $abilities, 'selected' => []])

                    <div>
                        <x-input-label for="expires_on" value="Expires on (optional)" />
                        <x-text-input id="expires_on" name="expires_on" type="date" class="mt-1 block w-full sm:w-60" :min="$today"
                            :value="is_string(old('expires_on')) ? old('expires_on') : ''" />
                        <p class="macho-form-help">The token stops working at the end of this day ({{ $timezone }}). Leave blank for no expiry.</p>
                        <x-input-error :messages="$errors->get('expires_on')" class="mt-2" />
                    </div>
                </div>
            </x-ui.card>

            <div class="flex items-center gap-3">
                <x-primary-button>Create token</x-primary-button>
                <a href="{{ route('developer.index') }}" class="macho-secondary-action">Cancel</a>
            </div>
        </form>
    </div>
</x-app-layout>
