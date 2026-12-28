<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Hotspot</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Captive portal</h2>
            <p class="mt-2 text-sm">The page hotspot customers use to buy access and log in.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <x-ui.alert-banner role="status">{{ session('status') }}</x-ui.alert-banner>
            @endif

            @if ($portalHost === null)
                <x-ui.alert-banner tone="warning">The portal address is not valid. Set HOTSPOT_PORTAL_URL or APP_URL to the public address of this app.</x-ui.alert-banner>
            @endif

            <x-ui.table-shell title="Hotspot routers" subtitle="Install each router's login.html so customers are sent to its portal.">
                @if ($rows->isEmpty())
                    <x-ui.empty-state label="Captive portal" title="No hotspot routers yet"
                                      message="Connect a router and turn on the Hotspot service to get its portal link."
                                      :action="auth()->user()->can('routers.view') ? 'Open routers' : null"
                                      :href="auth()->user()->can('routers.view') ? route('routers.index') : null" />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Router</th>
                                    <th>Portal link</th>
                                    <th>Gateway</th>
                                    <th>Packages</th>
                                    <th class="text-right">Setup</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td data-label="Router">
                                            <span class="font-semibold text-slate-900">{{ $row['router']->name }}</span>
                                            @if ($row['router']->site)
                                                <span class="block text-xs text-slate-500">{{ $row['router']->site->name }}</span>
                                            @endif
                                        </td>
                                        <td data-label="Portal link">
                                            @if ($row['url'])
                                                <a href="{{ $row['url'] }}" target="_blank" rel="noopener" class="macho-inline-link break-all font-mono text-xs">{{ $row['url'] }}</a>
                                            @else
                                                <span class="text-slate-500">Unavailable</span>
                                            @endif
                                        </td>
                                        <td data-label="Gateway">
                                            @if ($row['gateway'])
                                                <span class="font-mono text-xs">{{ $row['gateway'] }}</span>
                                            @else
                                                <x-ui.status-badge status="warning">No subnet</x-ui.status-badge>
                                            @endif
                                        </td>
                                        <td data-label="Packages">{{ $row['packages'] }}</td>
                                        <td data-label="Setup" class="text-right">
                                            @if ($row['url'] && $portalHost)
                                                <a href="{{ route('hotspot.login-page', $row['router']->id) }}" class="macho-secondary-action whitespace-nowrap">Download login.html</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.table-shell>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="space-y-6">
                    <x-ui.card title="Customer usernames" subtitle="Each purchase or voucher redemption creates a new hotspot customer with a generated username.">
                        <form method="POST" action="{{ route('hotspot.update') }}" class="space-y-4">
                            @csrf
                            @method('PATCH')
                            <div>
                                <x-input-label for="username_prefix" value="Username prefix" />
                                <x-text-input id="username_prefix" name="username_prefix" class="mt-1 block w-full font-mono"
                                              :value="old('username_prefix', $prefix)" maxlength="{{ $maxPrefix }}"
                                              pattern="[A-Za-z0-9._@+\-]*" autocomplete="off" spellcheck="false" />
                                <p class="macho-form-help">Letters, digits and . _ @ + - only, up to {{ $maxPrefix }} characters. Leave blank for no prefix. Example: <span class="font-mono">{{ $example }}</span></p>
                                <x-input-error :messages="$errors->get('username_prefix')" class="mt-2" />
                            </div>
                            <x-primary-button>Save prefix</x-primary-button>
                        </form>
                    </x-ui.card>

                    <x-ui.card title="What customers see">
                        <ul class="space-y-2 text-sm text-slate-700">
                            <li>Live hotspot and data bundle packages priced above zero that are available on the router.</li>
                            <li>{{ filled($account->terms) ? 'Customers must accept your terms before paying.' : 'No terms are set, so customers pay without accepting terms.' }}</li>
                            <li>{{ $vouchers ? 'Voucher login is available.' : 'Voucher login appears once vouchers are enabled.' }}</li>
                        </ul>
                        <div class="mt-4 flex flex-wrap gap-4 text-sm">
                            <a href="{{ route('workspace.settings') }}" class="macho-inline-link">Edit branding and terms</a>
                            @can('packages.view')
                                <a href="{{ route('packages.index') }}" class="macho-inline-link">Manage packages</a>
                            @endcan
                        </div>
                    </x-ui.card>
                </div>

                <x-ui.card title="Preview" subtitle="How the portal looks to customers. Forms are disabled here.">
                    @php($first = $rows->first()['router'] ?? null)
                    @if ($rows->count() > 1)
                        <label for="preview-router" class="macho-form-label">Router</label>
                        <select id="preview-router" class="mt-1 mb-4 block w-full rounded-md border-slate-300 shadow-sm"
                                onchange="document.getElementById('hotspot-preview').src = this.value">
                            @foreach ($rows as $row)
                                <option value="{{ route('hotspot.preview', ['router' => $row['router']->id]) }}">{{ $row['router']->name }}</option>
                            @endforeach
                        </select>
                    @endif
                    <iframe id="hotspot-preview" title="Captive portal preview"
                            src="{{ route('hotspot.preview', $first ? ['router' => $first->id] : []) }}"
                            class="mx-auto block w-full rounded-2xl border border-slate-200 bg-slate-50"
                            style="max-width: 24rem; height: 40rem;" loading="lazy"></iframe>
                </x-ui.card>
            </div>
        </div>
    </div>
</x-app-layout>
