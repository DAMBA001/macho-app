@use('App\Services\Developer\WebhookEvents')

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Webhook</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $webhook->name }}</h2>
                <p class="mt-2 break-all text-sm">{{ $webhook->host() }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('developer.index') }}" class="macho-dark-action">API and webhooks</a>
                <a href="{{ route('developer.webhooks.edit', $webhook) }}" class="macho-primary-action">Edit webhook</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('developer.partials.flash')

            @if ($secret)
                @include('developer.partials.secret', [
                    'title' => 'Signing secret',
                    'subtitle' => 'Use this secret on your receiver to check that deliveries come from MACHO.',
                    'value' => $secret['value'],
                ])
            @endif

            <div class="grid gap-6 lg:grid-cols-2">
                <x-ui.card title="Details">
                    <dl class="space-y-4 text-sm">
                        <div>
                            <dt class="font-semibold text-slate-500">Status</dt>
                            <dd class="mt-1"><x-ui.status-badge :status="$webhook->is_active ? 'active' : 'warning'">{{ $webhook->is_active ? 'Active' : 'Paused' }}</x-ui.status-badge></dd>
                        </div>
                        <div>
                            <dt class="font-semibold text-slate-500">Endpoint URL</dt>
                            <dd class="mt-1 break-all font-mono text-slate-800">{{ $webhook->url }}</dd>
                        </div>
                        <div>
                            <dt class="font-semibold text-slate-500">Events</dt>
                            <dd class="mt-1">
                                <ul class="space-y-1">
                                    @foreach ((array) $webhook->events as $event)
                                        <li>{{ WebhookEvents::label($event) }} <span class="font-mono text-xs text-slate-500">{{ $event }}</span></li>
                                    @endforeach
                                </ul>
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-6 flex flex-wrap gap-3">
                        @if ($webhook->is_active)
                            <form method="POST" action="{{ route('developer.webhooks.test', $webhook) }}">
                                @csrf
                                <button type="submit" class="macho-secondary-action">Send test event</button>
                            </form>
                            <form method="POST" action="{{ route('developer.webhooks.pause', $webhook) }}">
                                @csrf
                                <button type="submit" class="macho-secondary-action">Pause</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('developer.webhooks.resume', $webhook) }}">
                                @csrf
                                <button type="submit" class="macho-primary-action">Resume</button>
                            </form>
                        @endif
                    </div>
                </x-ui.card>

                <x-ui.card title="Verifying deliveries">
                    <p class="text-sm text-slate-700">Each delivery is a JSON POST with these headers:</p>
                    <ul class="mt-3 space-y-2 text-sm text-slate-700">
                        <li><code class="font-mono">X-Macho-Timestamp</code>: when the delivery was signed, in Unix seconds.</li>
                        <li><code class="font-mono">X-Macho-Signature</code>: <code class="font-mono">sha256=</code> followed by the HMAC-SHA256 of the timestamp, a dot and the raw body, keyed with the signing secret.</li>
                        <li><code class="font-mono">X-Macho-Event-Id</code>: stays the same across retries, so you can ignore repeats.</li>
                    </ul>
                    <p class="mt-3 text-sm text-slate-700">Reply with a 2xx status. Failed deliveries are retried up to {{ \App\Jobs\Developer\DeliverWebhook::maxAttempts() }} attempts in total. Redirects are not followed.</p>

                    <form method="POST" action="{{ route('developer.webhooks.rotate', $webhook) }}" class="mt-6" x-data="{ confirming: false }">
                        @csrf
                        <button type="button" x-show="!confirming" @click="confirming = true" class="macho-secondary-action">Replace signing secret</button>
                        <div x-show="confirming" style="display: none;">
                            <p class="text-sm font-semibold text-amber-800">The current secret stops working immediately.</p>
                            <div class="mt-3 flex flex-wrap items-center gap-3">
                                <button type="submit" class="macho-primary-action whitespace-nowrap">Replace secret</button>
                                <button type="button" @click="confirming = false" class="macho-secondary-action whitespace-nowrap">Keep it</button>
                            </div>
                        </div>
                    </form>
                </x-ui.card>
            </div>

            <x-ui.table-shell title="Deliveries" :subtitle="'Times shown in '.$timezone">
                @if ($deliveries->isEmpty())
                    <x-ui.empty-state label="Deliveries" title="No deliveries yet" message="Send a test event to check that your endpoint receives deliveries." />
                @else
                    @include('developer.partials.deliveries', ['showWebhook' => false])
                    <x-ui.pagination :items="$deliveries" />
                @endif
            </x-ui.table-shell>

            <x-ui.delete-panel :action="route('developer.webhooks.destroy', $webhook)" title="Delete webhook"
                message="Stop sending events to this endpoint and remove its delivery history." label="Delete webhook" />
        </div>
    </div>
</x-app-layout>
