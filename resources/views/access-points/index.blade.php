<x-app-layout>
    @php
        $canManageOperationalData = app(\App\Services\RolePermissionService::class)
            ->canManageOperationalData(auth()->user());
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">AP inventory</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Access Points
                </h2>
                <p class="mt-2 text-sm">
                    Confirmed AP inventory{{ $site ? ' for ' . $site->name : '' }}.
                </p>
            </div>

            <div class="flex gap-2">
                @if ($site)
                    <a href="{{ route('sites.show', $site) }}"
                       class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                        Back to Site
                    </a>
                @endif

                <a href="{{ route('sites.index') }}"
                   class="macho-primary-action">
                    View Sites
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">

            @if (session('success'))
                <div class="macho-flash-success">
                    {{ session('success') }}
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Confirmed APs</p>
                    <p class="text-3xl font-bold text-gray-900">{{ $accessPoints->total() }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Online</p>
                    <p class="text-3xl font-bold text-green-700">{{ $onlineCount }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Missing / Offline</p>
                    <p class="text-3xl font-bold text-red-700">
                        {{ $downCount }}
                    </p>
                </div>
            </div>

            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Confirmed Access Points</h3>
                            <p class="text-sm text-gray-500">
                                These APs were confirmed from scan results and can later be placed into chains.
                            </p>
                        </div>
                    </div>

                    @if ($accessPoints->count() === 0)
                        @if ($canManageOperationalData)
                        <x-ui.empty-state
                            label="Access points" title="No confirmed APs yet"
                            message="Run Scan for APs, review confidence and field details, then confirm physical APs into inventory."
                            action="Open Guided Setup"
                            :href="route('setup.index')" />
                        @else
                            <x-ui.empty-state label="Access points" title="No confirmed APs yet" message="An owner or admin can run a scan and confirm field-verified APs into inventory." />
                        @endif
                    @else
                        <div class="macho-table macho-table-stacked overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50">
                                <tr class="border-b">
                                    <th class="text-left py-3">Name</th>
                                    <th class="text-left py-3">MAC Address</th>
                                    <th class="text-left py-3">Site</th>
                                    <th class="text-left py-3">MikroTik</th>
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-left py-3">Last Seen</th>
                                    <th class="text-right py-3">Action</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($accessPoints as $accessPoint)
                                    <tr class="border-b">
                                        <td data-label="Name" class="py-3 font-semibold">{{ $accessPoint->name }}</td>

                                        <td data-label="MAC Address" class="macho-id py-3">{{ $accessPoint->mac_address }}</td>

                                        <td data-label="Site" class="py-3">
                                            <a href="{{ route('sites.show', $accessPoint->site) }}"
                                               class="macho-inline-link">
                                                {{ $accessPoint->site?->name ?? 'N/A' }}
                                            </a>
                                        </td>

                                        <td data-label="MikroTik" class="py-3">{{ $accessPoint->mikrotikDevice?->name ?? 'N/A' }}</td>

                                        <td data-label="Status" class="py-3">
                                            @if ($accessPoint->status === 'online')
                                                <x-ui.status-badge status="online" />
                                            @elseif (in_array($accessPoint->status, ['missing', 'offline']))
                                                <x-ui.status-badge :status="$accessPoint->status" />
                                            @else
                                                <x-ui.status-badge :status="$accessPoint->status" />
                                            @endif
                                        </td>

                                        <td data-label="Last Seen" class="py-3">
                                            {{ $accessPoint->last_seen_at ? $accessPoint->last_seen_at->diffForHumans() : 'Never' }}
                                        </td>

                                        <td data-label="Action" class="py-3 text-right">
                                            <a href="{{ route('access-points.show', $accessPoint) }}"
                                               class="macho-inline-link">
                                                Open
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <x-ui.pagination :items="$accessPoints" />
        </div>
    </div>
</x-app-layout>
