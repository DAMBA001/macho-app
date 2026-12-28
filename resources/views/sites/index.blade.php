<x-app-layout>
    @php
        $canManageOperationalData = app(\App\Services\RolePermissionService::class)
            ->canManageOperationalData(auth()->user());
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Network footprint</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Sites
                </h2>
                <p class="mt-2 text-sm">
                    Manage ISP locations, MikroTik gateways, scans, and AP chains.
                </p>
            </div>

            @if ($canManageOperationalData)
                <a href="{{ route('sites.create') }}"
                   class="macho-primary-action">
                    Add Site
                </a>
            @endif
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">

            @if (session('success'))
                <div class="macho-flash-success">
                    {{ session('success') }}
                </div>
            @endif

            <div class="macho-card">
                <div class="p-6">
                    @if ($sites->count() === 0)
                        @if ($canManageOperationalData)
                            <x-ui.empty-state label="Sites"
                                title="No sites yet"
                                message="Create your first site, then add a MikroTik gateway and run Scan for APs to detect access points and connected devices."
                                action="Open Guided Setup"
                                :href="route('setup.index')" />
                        @else
                            <x-ui.empty-state label="Sites"
                                title="No sites yet"
                                message="Ask an owner or admin to create the first site before monitoring can begin." />
                        @endif
                    @else
                        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 class="font-bold text-gray-900">Your Sites</h3>
                                <p class="text-sm text-gray-500">Open a site to manage gateways, monitoring, scans, and chains.</p>
                            </div>

                            @if ($canManageOperationalData)
                                <a href="{{ route('sites.create') }}"
                                   class="macho-primary-action px-3 py-2 text-xs">
                                    Add Another Site
                                </a>
                            @endif
                        </div>

                        <div class="macho-table macho-table-stacked overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50">
                                <tr class="border-b">
                                    <th class="text-left py-3 px-3">Site Name</th>
                                    <th class="text-left py-3">Location</th>
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-right py-3">Actions</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($sites as $site)
                                    <tr class="border-b hover:bg-slate-50">
                                        <td data-label="Site Name" class="py-3 px-3 font-semibold">
                                            {{ $site->name }}
                                        </td>

                                        <td data-label="Location" class="py-3">
                                            {{ $site->location ?? '—' }}
                                        </td>

                                        <td data-label="Status" class="py-3">
                                            <x-ui.status-badge :status="$site->status" />
                                        </td>

                                        <td data-label="Actions" class="py-3 text-right">
                                            <div class="macho-table-actions">
                                                <a href="{{ route('sites.show', $site) }}"
                                                   class="macho-inline-link">
                                                    Open Site
                                                </a>

                                                @if ($canManageOperationalData)
                                                    <a href="{{ route('mikrotik-devices.create', $site) }}"
                                                       class="macho-inline-link">
                                                        Add MikroTik
                                                    </a>

                                                    <a href="{{ route('sites.edit', $site) }}"
                                                       class="macho-inline-link">
                                                        Edit
                                                    </a>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <x-ui.pagination :items="$sites" />

            <div class="mt-6">
                <a href="{{ route('dashboard') }}"
                   class="text-sm text-gray-600 hover:text-gray-900">
                    ← Back to Dashboard
                </a>
            </div>

        </div>
    </div>
</x-app-layout>
