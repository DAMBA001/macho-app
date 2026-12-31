<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Network</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Routers</h2>
                <p class="mt-2 text-sm">Connect MikroTik routers over a secure tunnel and set up subscriber services.</p>
            </div>

            @can('routers.manage')
                <div class="flex flex-wrap gap-3">
                    <a href="{{ route('routers.alerts') }}" class="macho-secondary-action">Router alerts</a>
                    <a href="#add-router" class="macho-primary-action">Add router</a>
                </div>
            @endcan
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('network.partials.flash')

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Routers" :value="$routers->total()" icon="router" />
                <x-ui.stat-card label="Online over tunnel" :value="$online" icon="network" />
                <x-ui.stat-card label="Not connected" :value="$routers->total() - $connected" icon="shield" />
            </div>

            <x-ui.table-shell title="Your routers" subtitle="Open a router to connect it or manage its services.">
                @if ($routers->isEmpty())
                    <x-ui.empty-state label="Routers" title="No routers yet" message="Add a MikroTik router to start connecting subscribers." />
                @else
                    <div class="macho-table macho-table-stacked overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50">
                                <tr class="border-b">
                                    <th class="px-3 py-3 text-left">Router</th>
                                    <th class="px-3 py-3 text-left">Identity</th>
                                    <th class="px-3 py-3 text-left">Connection</th>
                                    <th class="px-3 py-3 text-left">Mode</th>
                                    <th class="px-3 py-3 text-left">Services</th>
                                    <th class="px-3 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($routers as $router)
                                    @php $connection = $router->routerConnection; @endphp
                                    <tr class="border-b hover:bg-slate-50">
                                        <td data-label="Router" class="px-3 py-3">
                                            <a href="{{ route('routers.show', $router) }}" class="macho-inline-link">{{ $router->name }}</a>
                                            <p class="text-xs text-slate-500">{{ $router->site?->name }} · {{ $router->host }}</p>
                                        </td>
                                        <td data-label="Identity" class="px-3 py-3">
                                            {{ $router->router_identity ?: 'Unknown' }}
                                            @if ($router->routeros_version)
                                                <p class="text-xs text-slate-500">RouterOS {{ $router->routeros_version }}</p>
                                            @endif
                                        </td>
                                        <td data-label="Connection" class="px-3 py-3">@include('network.partials.status', ['connection' => $connection])</td>
                                        <td data-label="Mode" class="px-3 py-3">{{ $connection ? ($connection->mode->value === 'managed' ? 'Managed' : 'Read-only') : '—' }}</td>
                                        <td data-label="Services" class="px-3 py-3">
                                            {{ collect([$connection?->pppoe_enabled ? 'PPPoE' : null, $connection?->hotspot_enabled ? 'Hotspot' : null])->filter()->implode(', ') ?: '—' }}
                                        </td>
                                        <td data-label="Actions" class="px-3 py-3 text-right">
                                            <a href="{{ route('routers.show', $router) }}" class="macho-inline-link">Open</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$routers" />
                @endif
            </x-ui.table-shell>

            @can('routers.manage')
                <x-ui.card id="add-router" title="Add router" subtitle="Register a MikroTik router. You will connect it with a setup command next.">
                    @if (! $canAdd)
                        <x-ui.alert-banner tone="warning">You have reached your plan router limit. Upgrade from Billing to add more routers.</x-ui.alert-banner>
                    @else
                        <form method="POST" action="{{ route('routers.store') }}" class="grid gap-4 sm:grid-cols-2">
                            @csrf
                            <div>
                                <x-input-label for="name" value="Router name" />
                                <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name')" required />
                                <x-input-error :messages="$errors->get('name')" class="mt-2" />
                            </div>

                            <div>
                                @if ($sites->isNotEmpty())
                                    <x-input-label for="site_id" value="Site" />
                                    <select id="site_id" name="site_id" class="mt-1 block w-full rounded-md border-slate-300 shadow-sm" required>
                                        @foreach ($sites as $site)
                                            <option value="{{ $site->id }}" @selected((string) old('site_id') === (string) $site->id)>{{ $site->name }}</option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$errors->get('site_id')" class="mt-2" />
                                @else
                                    <x-input-label value="Site" />
                                    <p class="mt-2 text-sm text-slate-600">A "Main site" will be created for this router.</p>
                                @endif
                            </div>

                            <div>
                                <x-input-label for="host" value="Public IP or hostname" />
                                <x-text-input id="host" name="host" type="text" class="mt-1 block w-full" :value="old('host')" placeholder="router.example.com" required />
                                <p class="mt-1 text-xs text-slate-500">Used for monitoring. Management runs over the tunnel.</p>
                                <x-input-error :messages="$errors->get('host')" class="mt-2" />
                            </div>

                            <div>
                                <x-input-label for="ssh_port" value="SSH port" />
                                <x-text-input id="ssh_port" name="ssh_port" type="number" class="mt-1 block w-full" :value="old('ssh_port', 22)" required />
                                <p class="mt-1 text-xs text-slate-500">Allowed ports: {{ $allowedPorts }}</p>
                                <x-input-error :messages="$errors->get('ssh_port')" class="mt-2" />
                            </div>

                            <div class="sm:col-span-2">
                                <x-primary-button>Add router</x-primary-button>
                            </div>
                        </form>
                    @endif
                </x-ui.card>
            @endcan
        </div>
    </div>
</x-app-layout>
