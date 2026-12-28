@use('App\Services\Developer\ApiAbilities')
@use('App\Services\Developer\WebhookEvents')
@php
    $when = fn ($time) => $time ? $time->copy()->setTimezone($timezone)->format('j M Y, H:i') : null;
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Workspace</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">API and webhooks</h2>
                <p class="mt-2 text-sm">Give other systems read-only access to your data and notify them when things change.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('developer.webhooks.create') }}" class="macho-dark-action">Add webhook</a>
                <a href="{{ route('developer.tokens.create') }}" class="macho-primary-action">Create API token</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('developer.partials.flash')

            @if ($secret)
                @include('developer.partials.secret', [
                    'title' => 'New API token'.($secretName ? ': '.$secretName : ''),
                    'subtitle' => 'Send this token in the Authorization header as a bearer token.',
                    'value' => $secret['value'],
                ])
            @endif

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-ui.stat-card label="Active API tokens" :value="number_format($stats['tokens'])" />
                <x-ui.stat-card label="Active webhooks" :value="number_format($stats['webhooks'])" />
                <x-ui.stat-card label="Delivered" :value="number_format($stats['delivered'])" hint="Last 24 hours" />
                <x-ui.stat-card label="Failed deliveries" :value="number_format($stats['failed'])" hint="Last 24 hours" />
            </div>

            <x-ui.table-shell title="API tokens" :subtitle="'Read-only access to '.url('/api/v1').'. Each token may make '.number_format((int) config('developer.api.rate_limit_per_minute')).' requests a minute.'">
                @if ($tokens->isEmpty())
                    <x-ui.empty-state label="API tokens" title="No API tokens yet"
                        message="Create a token to let another system read subscribers, packages or payments."
                        action="Create API token" :href="route('developer.tokens.create')" />
                @else
                    <div class="macho-table macho-table-stacked" data-tokens>
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Access</th>
                                    <th>Status</th>
                                    <th>Last used</th>
                                    <th>Expires</th>
                                    <th><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tokens as $token)
                                    <tr>
                                        <td data-label="Name">
                                            <div class="font-semibold">{{ $token->name }}</div>
                                            <div class="text-xs text-slate-500">Created by {{ $token->user?->name ?? 'a former staff member' }}</div>
                                        </td>
                                        <td data-label="Access">{{ collect($token->abilities)->map(fn ($ability) => ApiAbilities::label($ability))->implode(', ') }}</td>
                                        <td data-label="Status" class="whitespace-nowrap">
                                            <x-ui.status-badge :status="$token->isUsable() ? 'active' : 'unknown'">{{ ucfirst($token->status()) }}</x-ui.status-badge>
                                        </td>
                                        <td data-label="Last used" class="whitespace-nowrap">{{ $when($token->last_used_at) ?? 'Never' }}</td>
                                        <td data-label="Expires" class="whitespace-nowrap">{{ $token->expires_at?->setTimezone($timezone)->format('j M Y') ?? 'Never' }}</td>
                                        <td data-label="Actions" class="text-right">
                                            @if ($token->isUsable())
                                                <form method="POST" action="{{ route('developer.tokens.destroy', $token) }}" x-data="{ confirming: false }" class="inline-flex flex-wrap items-center gap-2">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="button" x-show="!confirming" @click="confirming = true" class="text-sm font-semibold text-red-700 hover:underline">Revoke</button>
                                                    <button type="submit" x-show="confirming" style="display: none;" class="rounded-md bg-red-700 px-3 py-1 text-sm font-semibold text-white hover:bg-red-800">Confirm revoke</button>
                                                    <button type="button" x-show="confirming" style="display: none;" @click="confirming = false" class="text-sm text-slate-600 hover:underline">Keep</button>
                                                </form>
                                            @else
                                                <span class="text-slate-400">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.table-shell>

            <x-ui.table-shell title="Webhooks" subtitle="Signed notifications sent to your HTTPS endpoints.">
                @if ($webhooks->isEmpty())
                    <x-ui.empty-state label="Webhooks" title="No webhooks yet"
                        message="Add a webhook to hear about payments and subscriber changes as they happen."
                        action="Add webhook" :href="route('developer.webhooks.create')" />
                @else
                    <div class="macho-table macho-table-stacked" data-webhooks>
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Webhook</th>
                                    <th>Events</th>
                                    <th>Status</th>
                                    <th class="whitespace-nowrap">Last delivery</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($webhooks as $webhook)
                                    <tr>
                                        <td data-label="Webhook">
                                            <div><a href="{{ route('developer.webhooks.show', $webhook) }}" class="macho-inline-link font-semibold">{{ $webhook->name }}</a></div>
                                            <div class="break-words text-xs text-slate-500">{{ $webhook->host() }}</div>
                                        </td>
                                        <td data-label="Events">
                                            @if (count((array) $webhook->events) === count(WebhookEvents::ALL))
                                                All events
                                            @else
                                                {{ collect($webhook->events)->map(fn ($event) => WebhookEvents::label($event))->implode(', ') }}
                                            @endif
                                        </td>
                                        <td data-label="Status" class="whitespace-nowrap">
                                            <x-ui.status-badge :status="$webhook->is_active ? 'active' : 'warning'">{{ $webhook->is_active ? 'Active' : 'Paused' }}</x-ui.status-badge>
                                        </td>
                                        <td data-label="Last delivery" class="whitespace-nowrap">
                                            @if ($last = $latest->get($webhook->id))
                                                @include('developer.partials.delivery-status', ['status' => $last->status])
                                            @else
                                                <span class="text-slate-400">None yet</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.table-shell>

            <x-ui.table-shell title="Recent deliveries" :subtitle="'Times shown in '.$timezone">
                @if ($deliveries->isEmpty())
                    <x-ui.empty-state label="Deliveries" title="No deliveries yet" message="Webhook deliveries and their status will appear here." />
                @else
                    @include('developer.partials.deliveries')
                @endif
            </x-ui.table-shell>

            <x-ui.card title="Using the API" subtitle="All endpoints are read-only GET requests that return JSON.">
                <ul class="space-y-1 font-mono text-sm text-slate-700">
                    <li class="break-all">GET {{ url('/api/v1/subscribers') }}</li>
                    <li class="break-all">GET {{ url('/api/v1/packages') }}</li>
                    <li class="break-all">GET {{ url('/api/v1/payments') }}</li>
                </ul>
                <p class="mt-3 text-sm text-slate-600">Add an ID to the end of an address to read one record. Send <code class="font-mono">Authorization: Bearer &lt;token&gt;</code> with every request.</p>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
