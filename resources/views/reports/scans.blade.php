<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Report</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Scan History Report</h2>
                <p class="mt-2 text-sm">Account-scoped scan history and scan counts.</p>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('reports.scans.csv') }}" class="macho-primary-action">Export CSV</a>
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
                            <th class="text-left py-3">Scan ID</th>
                            <th class="text-left py-3">Site</th>
                            <th class="text-left py-3">MikroTik</th>
                            <th class="text-left py-3">Type</th>
                            <th class="text-left py-3">Status</th>
                            <th class="text-left py-3">Devices</th>
                            <th class="text-left py-3">Likely APs</th>
                            <th class="text-left py-3">Faults</th>
                            <th class="text-left py-3">Started</th>
                            <th class="text-left py-3">Finished</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($scanResults as $scanResult)
                            <tr class="border-b">
                                <td data-label="Scan ID" class="py-3 font-semibold">#{{ $scanResult->id }}</td>
                                <td data-label="Site" class="py-3">{{ $scanResult->site?->name ?? 'N/A' }}</td>
                                <td data-label="MikroTik" class="py-3">{{ $scanResult->mikrotikDevice?->name ?? 'N/A' }}</td>
                                <td data-label="Type" class="py-3">{{ $scanResult->scan_type }}</td>
                                <td data-label="Status" class="py-3"><x-ui.status-badge :status="$scanResult->scan_status" /></td>
                                <td data-label="Devices" class="py-3">{{ $scanResult->detected_devices_count }}</td>
                                <td data-label="Likely APs" class="py-3">{{ $scanResult->likely_aps_count }}</td>
                                <td data-label="Faults" class="py-3">{{ $scanResult->fault_detections_count }}</td>
                                <td data-label="Started" class="py-3">{{ $scanResult->started_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                                <td data-label="Finished" class="py-3">{{ $scanResult->finished_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="py-10 text-center text-gray-500">
                                    No scans yet. Open a site, add a MikroTik gateway, then run Scan for APs.
                                </td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <x-ui.pagination :items="$scanResults" />
        </div>
    </div>
</x-app-layout>
