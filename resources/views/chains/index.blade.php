<x-app-layout>
    @php
        $canRunOperationalActions = app(\App\Services\RolePermissionService::class)
            ->canRunOperationalActions(auth()->user());
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Topology paths</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Chains
                </h2>
                <p class="mt-2 text-sm">
                    Ordered AP paths{{ $site ? ' for ' . $site->name : '' }} from MikroTik gateway outward.
                </p>
            </div>

            <div class="flex gap-2">
                @if ($site)
                    <a href="{{ route('sites.show', $site) }}"
                       class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                        Back to Site
                    </a>
                @endif

                @if ($canRunOperationalActions)
                    <a href="{{ route('chains.create', $site ? ['site' => $site->id] : []) }}"
                       class="macho-primary-action">
                        Create Chain
                    </a>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">

            @if (session('success'))
                <div class="mb-4 p-4 bg-green-50 border border-green-200 text-green-800 rounded-md">
                    {{ session('success') }}
                </div>
            @endif

            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    @if ($chains->count() === 0)
                        @if ($canRunOperationalActions)
                            <x-ui.empty-state label="Chains"
                                title="No chains yet"
                                message="Confirm APs from a scan result, then create a chain in upstream/downstream order for Fault Check."
                                action="Open Guided Setup"
                                :href="route('setup.index')" />
                        @else
                            <x-ui.empty-state label="Chains"
                                title="No chains yet"
                                message="Confirm APs from a scan result, then ask an operator to create the first path." />
                        @endif
                    @else
                        <div class="macho-table macho-table-stacked overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50">
                                <tr class="border-b">
                                    <th class="text-left py-3">Chain</th>
                                    <th class="text-left py-3">Site</th>
                                    <th class="text-left py-3">Source MikroTik</th>
                                    <th class="text-left py-3">APs</th>
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-right py-3">Actions</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($chains as $chain)
                                    <tr class="border-b">
                                        <td data-label="Chain" class="py-3 font-semibold">{{ $chain->name }}</td>

                                        <td data-label="Site" class="py-3">
                                            <a href="{{ route('sites.show', $chain->site) }}"
                                               class="text-indigo-600 hover:text-indigo-800 font-semibold">
                                                {{ $chain->site?->name ?? 'N/A' }}
                                            </a>
                                        </td>

                                        <td data-label="Source MikroTik" class="py-3">{{ $chain->mikrotikDevice?->name ?? 'N/A' }}</td>

                                        <td data-label="APs" class="py-3">{{ $chain->nodes_count }}</td>

                                        <td data-label="Status" class="py-3">
                                            <x-ui.status-badge :status="$chain->status" />
                                        </td>

                                        <td data-label="Actions" class="py-3 text-right">
                                            <div class="flex justify-end gap-3">
                                                <a href="{{ route('chains.show', $chain) }}"
                                                   class="text-indigo-600 hover:text-indigo-800 font-semibold">
                                                    View
                                                </a>

                                                @if ($canRunOperationalActions)
                                                    <a href="{{ route('chains.edit', $chain) }}"
                                                       class="text-gray-700 hover:text-gray-900 font-semibold">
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

            <x-ui.pagination :items="$chains" />
        </div>
    </div>
</x-app-layout>
