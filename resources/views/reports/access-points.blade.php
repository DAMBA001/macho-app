<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Report</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">AP Inventory Report</h2>
                <p class="mt-2 text-sm">Confirmed access points for this account.</p>
            </div>

            <div class="flex gap-2">
                <a href="{{ route('reports.access-points.csv') }}" class="macho-primary-action">Export CSV</a>
                <a href="{{ route('reports.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Reports</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card overflow-hidden">
                <div class="macho-table macho-table-stacked overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-slate-50">
                        <tr class="border-b">
                            <th class="text-left py-3">AP name</th>
                            <th class="text-left py-3">MAC</th>
                            <th class="text-left py-3">Vendor</th>
                            <th class="text-left py-3">Site</th>
                            <th class="text-left py-3">Source MikroTik</th>
                            <th class="text-left py-3">Status</th>
                            <th class="text-left py-3">Location</th>
                            <th class="text-left py-3">First seen</th>
                            <th class="text-left py-3">Last seen</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($accessPoints as $accessPoint)
                            <tr class="border-b">
                                <td data-label="AP name" class="py-3 font-semibold">{{ $accessPoint->name }}</td>
                                <td data-label="MAC" class="py-3 font-mono">{{ $accessPoint->mac_address }}</td>
                                <td data-label="Vendor" class="py-3">{{ $accessPoint->vendor ?? 'N/A' }}</td>
                                <td data-label="Site" class="py-3">{{ $accessPoint->site?->name ?? 'N/A' }}</td>
                                <td data-label="Source MikroTik" class="py-3">{{ $accessPoint->mikrotikDevice?->name ?? 'N/A' }}</td>
                                <td data-label="Status" class="py-3"><x-ui.status-badge :status="$accessPoint->status" /></td>
                                <td data-label="Location" class="py-3">{{ $accessPoint->location ?? 'N/A' }}</td>
                                <td data-label="First seen" class="py-3">{{ $accessPoint->first_seen_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                                <td data-label="Last seen" class="py-3">{{ $accessPoint->last_seen_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="py-10 text-center text-slate-500">
                                    No confirmed APs yet. Run Scan for APs from a site, then confirm likely APs into inventory.
                                </td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <x-ui.pagination :items="$accessPoints" />
        </div>
    </div>
</x-app-layout>
