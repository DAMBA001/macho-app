@php
    $editing = $webhook->exists;
    $back = $editing ? route('developer.webhooks.show', $webhook) : route('developer.index');
    $old = fn (string $field) => is_string(old($field)) ? old($field) : (string) $webhook->{$field};
    $ports = implode(' or ', (array) config('developer.webhooks.allowed_ports'));
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">API and webhooks</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $editing ? 'Edit webhook' : 'Add webhook' }}</h2>
                <p class="mt-2 text-sm">Send signed notifications to another system when payments or subscribers change.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ $back }}" class="macho-dark-action">Back</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <form method="POST" action="{{ $editing ? route('developer.webhooks.update', $webhook) : route('developer.webhooks.store') }}"
              class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @csrf
            @if ($editing)
                @method('PUT')
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">Check the highlighted fields and try again.</x-ui.alert-banner>
            @endif

            <x-ui.card title="Webhook">
                <div class="space-y-5">
                    <div>
                        <x-input-label for="name" value="Name" />
                        <x-text-input id="name" name="name" class="mt-1 block w-full" maxlength="100" required
                            :value="$old('name')" placeholder="CRM updates" />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="url" value="Endpoint URL" />
                        <x-text-input id="url" name="url" type="url" class="mt-1 block w-full" maxlength="2048" required
                            :value="$old('url')" placeholder="https://hooks.example.com/macho" />
                        <p class="macho-form-help">Use an HTTPS address on the public internet, on port {{ $ports }}.</p>
                        <x-input-error :messages="$errors->get('url')" class="mt-2" />
                    </div>

                    @include('developer.partials.choices', ['name' => 'events', 'legend' => 'Events', 'options' => $events, 'selected' => $webhook->events ?? []])
                </div>
            </x-ui.card>

            <div class="flex items-center gap-3">
                <x-primary-button>{{ $editing ? 'Save webhook' : 'Add webhook' }}</x-primary-button>
                <a href="{{ $back }}" class="macho-secondary-action">Cancel</a>
            </div>
        </form>
    </div>
</x-app-layout>
