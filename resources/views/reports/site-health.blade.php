<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Report</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Site Health Report</h2>
                <p class="mt-2 text-sm">Site-level operational health summary.</p>
            </div>
            <a href="{{ route('reports.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Reports</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card overflow-hidden">
                <div class="macho-table macho-table-stacked overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-slate-50">
                        <tr class="border-b">
                            <th class="text-left py-3">Site</th>
                            <th class="text-left py-3">MikroTiks</th>
                            <th class="text-left py-3">Confirmed APs</th>
                            <th class="text-left py-3">Chains</th>
                            <th class="text-left py-3">Latest scan</th>
                            <th class="text-left py-3">Open faults</th>
                            <th class="text-left py-3">Unread alerts</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($sites as $site)
                            <tr class="border-b">
                                <td data-label="Site" class="py-3 font-semibold">{{ $site->name }}</td>
                                <td data-label="MikroTiks" class="py-3">{{ $site->mikrotik_devices_count }}</td>
                                <td data-label="Confirmed APs" class="py-3">{{ $site->confirmed_access_points_count }}</td>
                                <td data-label="Chains" class="py-3">{{ $site->chains_count }}</td>
                                <td data-label="Latest scan" class="py-3">{{ isset($latestScans[$site->id]) ? \Illuminate\Support\Carbon::parse($latestScans[$site->id])->format('Y-m-d H:i') : 'Never' }}</td>
                                <td data-label="Open faults" class="py-3">{{ $openFaultCounts[$site->id] ?? 0 }}</td>
                                <td data-label="Unread alerts" class="py-3">{{ $unreadAlertCounts[$site->id] ?? 0 }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-10 text-center text-gray-500">
                                    No sites yet. Create a site first, then add gateways, scans, APs, and chains.
                                </td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <x-ui.pagination :items="$sites" />
        </div>
    </div>
</x-app-layout>
