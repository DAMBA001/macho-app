@php
    $time = fn ($value) => $value ? $value->copy()->setTimezone($timezone)->format('j M Y, H:i') : 'Never';
    $managed = $connection?->mode?->value === 'managed';
    $downloaded = $connection && $connection->setup_token_hash === null;
    $online = $connection?->status?->value === 'online';
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Router</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $router->name }}</h2>
                <p class="mt-2 text-sm">{{ $router->site?->name }} · {{ $router->host }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                @can('subscribers.change_expiry')
                    <a href="{{ route('routers.compensation.create', $router) }}" class="macho-secondary-action">Outage compensation</a>
                @endcan
                <a href="{{ route('routers.index') }}" class="macho-secondary-action">All routers</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('network.partials.flash')

            @if ($setupCommand)
                <x-ui.card title="Setup command" subtitle="Paste this into the router's terminal as an administrator. It works once and expires in {{ (int) config('network.setup.token_ttl_minutes') }} minutes." x-data="{ copied: false }">
                    <textarea id="setup-command" x-ref="command" readonly rows="5" class="block w-full rounded-md border-slate-300 bg-slate-50 font-mono text-xs">{{ $setupCommand }}</textarea>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <button type="button" class="macho-primary-action" @click="$refs.command.select(); navigator.clipboard?.writeText($refs.command.value); copied = true" x-text="copied ? 'Copied' : 'Copy command'">Copy command</button>
                        <a href="{{ route('routers.show', $router) }}" class="macho-inline-link text-sm">Refresh status</a>
                    </div>
                    <p class="mt-3 text-xs text-slate-500">This command is shown only once. Creating a new one cancels it.</p>
                </x-ui.card>
            @endif

            <div class="grid gap-6 lg:grid-cols-2">
                <x-ui.card title="Connection">
                    <dl class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt class="text-slate-500">Status</dt>
                            <dd class="mt-1">@include('network.partials.status', ['connection' => $connection])</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Mode</dt>
                            <dd class="mt-1 font-semibold">{{ $connection ? ($managed ? 'Managed' : 'Read-only') : '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Tunnel address</dt>
                            <dd class="mt-1 font-mono">{{ $connection?->tunnel_ip ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Last handshake</dt>
                            <dd class="mt-1">{{ $connection?->last_handshake_at ? $time($connection->last_handshake_at) : 'Not reported' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">First connected</dt>
                            <dd class="mt-1">{{ $time($connection?->provisioned_at) }}</dd>
                        </div>
                        @if ($connection?->setup_token_expires_at)
                            <div>
                                <dt class="text-slate-500">Setup command expires</dt>
                                <dd class="mt-1">{{ $connection->setup_token_expires_at->isPast() ? 'Expired' : $time($connection->setup_token_expires_at) }}</dd>
                            </div>
                        @endif
                    </dl>

                    @if ($connection?->last_error)
                        <x-ui.alert-banner tone="warning" class="mt-4">{{ $connection->last_error }}</x-ui.alert-banner>
                    @endif

                    @if ($connection && ! $downloaded)
                        <p class="mt-4 text-sm text-slate-500">Run the setup command on the router, then refresh this page to check the connection.</p>
                    @endif

                    @can('routers.operate')
                        @if ($downloaded)
                            <form method="POST" action="{{ route('routers.check', $router) }}" class="mt-4">
                                @csrf
                                <button type="submit" class="macho-secondary-action">Check connection</button>
                            </form>
                        @endif
                    @endcan
                </x-ui.card>

                <x-ui.card title="Identity">
                    <dl class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt class="text-slate-500">Router identity</dt>
                            <dd class="mt-1 font-semibold">{{ $router->router_identity ?: 'Unknown' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">RouterOS</dt>
                            <dd class="mt-1">{{ $router->routeros_version ?: 'Unknown' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Board</dt>
                            <dd class="mt-1">{{ $router->board_name ?: 'Unknown' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Monitoring status</dt>
                            <dd class="mt-1"><x-ui.status-badge :status="$router->status" /></dd>
                        </div>
                    </dl>

                    @can('routers.manage')
                        <form method="POST" action="{{ route('routers.update', $router) }}" class="mt-5">
                            @csrf
                            @method('PATCH')
                            <x-input-label for="name" value="Router name" />
                            <div class="mt-1 flex flex-col gap-2 sm:flex-row">
                                <x-text-input id="name" name="name" type="text" class="block w-full" :value="old('name', $router->name)" required />
                                <button type="submit" class="macho-secondary-action">Rename</button>
                            </div>
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </form>
                    @endcan
                </x-ui.card>
            </div>

            @if ($connection)
                @include('network.partials.operations')
            @endif

            @can('routers.manage')
                <div class="grid gap-6 lg:grid-cols-2">
                    <x-ui.card title="{{ $connection ? 'Reconnect router' : 'Connect router' }}" subtitle="Creates a one-time RouterOS 7 command that sets up the tunnel, a management user and the RADIUS client.">
                        @if ($connection)
                            <x-ui.alert-banner tone="warning" class="mb-4">A new setup command replaces the current tunnel keys. The router stays disconnected until you run it.</x-ui.alert-banner>
                        @endif
                        <form method="POST" action="{{ route('routers.setup', $router) }}">
                            @csrf
                            <x-input-label for="setup_mode" value="Access mode" />
                            <select id="setup_mode" name="mode" class="mt-1 block w-full rounded-md border-slate-300 shadow-sm">
                                <option value="read_only" @selected(! $managed)>Read-only: view status and identity</option>
                                <option value="managed" @selected($managed)>Managed: allow service configuration</option>
                            </select>
                            <x-primary-button class="mt-4">{{ $connection ? 'Create new setup command' : 'Create setup command' }}</x-primary-button>
                        </form>
                    </x-ui.card>

                    @if ($connection)
                        <x-ui.card title="Access mode" subtitle="Read-only routers refuse every change from this platform.">
                            <form method="POST" action="{{ route('routers.mode', $router) }}">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="mode" value="{{ $managed ? 'read_only' : 'managed' }}">
                                <p class="text-sm text-slate-600">
                                    {{ $managed
                                        ? 'This router is managed. The platform can change its configuration.'
                                        : 'This router is read-only. The platform can only read its status.' }}
                                </p>
                                @if ($downloaded && ! $managed)
                                    <p class="mt-2 text-xs text-slate-500">After switching to managed, create and run a new setup command so the router grants write access.</p>
                                @endif
                                <button type="submit" class="macho-secondary-action mt-4">{{ $managed ? 'Switch to read-only' : 'Switch to managed' }}</button>
                            </form>
                        </x-ui.card>
                    @endif
                </div>
            @endcan

            @if ($connection)
                <x-ui.card title="Subscriber services" subtitle="Apply the standard PPPoE and Hotspot templates to the chosen ports.">
                    <dl class="grid gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-slate-500">Enabled</dt>
                            <dd class="mt-1 font-semibold">{{ collect([$connection->pppoe_enabled ? 'PPPoE' : null, $connection->hotspot_enabled ? 'Hotspot' : null])->filter()->implode(', ') ?: 'None' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Ports</dt>
                            <dd class="mt-1">{{ implode(', ', $connection->service_ports ?? []) ?: '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Subnet</dt>
                            <dd class="mt-1 font-mono">{{ $connection->service_subnet ?? '—' }}</dd>
                        </div>
                    </dl>

                    @can('routers.manage')
                        @if ($managed && $online)
                            <form method="POST" action="{{ route('routers.services', $router) }}" class="mt-5 space-y-4">
                                @csrf
                                <fieldset>
                                    <legend class="text-sm font-medium text-gray-700">Services</legend>
                                    <div class="mt-2 flex gap-6 text-sm">
                                        <label class="flex items-center gap-2"><input type="checkbox" name="services[]" value="pppoe" class="rounded border-slate-300" @checked(in_array('pppoe', old('services', [])))> PPPoE</label>
                                        <label class="flex items-center gap-2"><input type="checkbox" name="services[]" value="hotspot" class="rounded border-slate-300" @checked(in_array('hotspot', old('services', [])))> Hotspot</label>
                                    </div>
                                    <x-input-error :messages="$errors->get('services')" class="mt-2" />
                                </fieldset>
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <x-input-label for="ports" value="Ports" />
                                        <x-text-input id="ports" name="ports" type="text" class="mt-1 block w-full" :value="old('ports', implode(', ', $connection->service_ports ?? []))" placeholder="ether2, ether3" required />
                                        <p class="mt-1 text-xs text-slate-500">Interface names separated by commas. Leave out the internet uplink.</p>
                                        <x-input-error :messages="$errors->get('ports')" class="mt-2" />
                                    </div>
                                    <div>
                                        <x-input-label for="subnet" value="Subscriber subnet" />
                                        <x-text-input id="subnet" name="subnet" type="text" class="mt-1 block w-full" :value="old('subnet', $connection->service_subnet ?? config('network.services.default_subnet'))" />
                                        <p class="mt-1 text-xs text-slate-500">PPPoE uses the first half and Hotspot the second.</p>
                                        <x-input-error :messages="$errors->get('subnet')" class="mt-2" />
                                    </div>
                                </div>
                                <x-primary-button>Configure services</x-primary-button>
                            </form>
                        @else
                            <p class="mt-4 text-sm text-slate-500">{{ $managed ? 'Services can be configured once the router is online.' : 'Switch this router to managed mode to configure services.' }}</p>
                        @endif
                    @endcan
                </x-ui.card>
            @endif

            @if ($operations->isNotEmpty())
                <x-ui.table-shell title="Recent operations">
                    <ul class="divide-y divide-slate-100 text-sm">
                        @foreach ($operations as $operation)
                            <li class="py-3">
                                <div class="flex flex-wrap items-center gap-3">
                                    <span class="font-semibold">{{ \App\Services\Network\RouterOperations::label($operation->operation) }}</span>
                                    <x-ui.status-badge :status="match ($operation->status->value) { 'succeeded' => 'success', 'failed' => 'failed', default => 'pending' }">{{ ucfirst($operation->status->value) }}</x-ui.status-badge>
                                    <span class="text-xs text-slate-500">{{ $time($operation->created_at) }}</span>
                                </div>
                                @foreach ($operation->result['steps'] ?? [] as $step)
                                    <p class="mt-1 text-slate-600">{{ $step }}</p>
                                @endforeach
                                @if ($operation->error)
                                    <p class="mt-1 text-red-700">{{ $operation->error }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.table-shell>
            @endif

            @include('network.partials.history')

            @can('routers.manage')
                @if ($connection || $backups->isNotEmpty())
                    <x-ui.table-shell title="Configuration backups" subtitle="On-demand exports of the router configuration. Passwords, keys and script bodies are left out.">
                        @if ($connection && $downloaded && $online)
                            <form method="POST" action="{{ route('routers.backups.store', $router) }}" class="mb-4">
                                @csrf
                                <button type="submit" class="macho-secondary-action">Create backup</button>
                            </form>
                        @else
                            <p class="mb-4 text-sm text-slate-500">A backup can be created once the router is online.</p>
                        @endif

                        @if ($backups->isEmpty())
                            <p class="text-sm text-slate-500">No backups yet.</p>
                        @else
                            <ul class="divide-y divide-slate-100 text-sm">
                                @foreach ($backups as $backup)
                                    <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                                        <span>
                                            <span class="font-semibold">{{ $time($backup->created_at) }}</span>
                                            <span class="ml-2 text-xs text-slate-500">{{ number_format($backup->size_bytes / 1000, 1) }} kB</span>
                                        </span>
                                        <a href="{{ route('routers.backups.download', [$router, $backup->id]) }}" class="macho-inline-link">Download</a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </x-ui.table-shell>
                @endif

                @if ($connection)
                    <x-ui.card title="Release tunnel" subtitle="Removes this router from the tunnel server and frees its address. The router record stays." x-data="{ confirming: false }">
                        <button type="button" x-show="!confirming" @click="confirming = true" class="macho-secondary-action">Release tunnel</button>
                        <form method="POST" action="{{ route('routers.release', $router) }}" x-show="confirming" style="display: none;" class="flex flex-wrap items-center gap-3">
                            @csrf
                            @method('DELETE')
                            <span class="text-sm font-semibold text-red-800">The router will be disconnected.</span>
                            <button type="submit" class="rounded-md bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800">Yes, release tunnel</button>
                            <button type="button" @click="confirming = false" class="macho-secondary-action">Cancel</button>
                        </form>
                    </x-ui.card>
                @endif

                <x-ui.delete-panel :action="route('routers.destroy', $router)" title="Delete router" message="Releases the tunnel connection and permanently removes this router and its monitoring history." label="Delete router" />
            @endcan
        </div>
    </div>
</x-app-layout>
