<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Scan telemetry</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Scan History
                </h2>
                <p class="mt-2 text-sm">
                    Account-scoped Scan for APs history across MikroTik gateways.
                </p>
            </div>

            <a href="{{ route('sites.index') }}"
               class="macho-primary-action">
                Open Sites
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    @if ($scanResults->count() === 0)
                        <x-ui.empty-state label="Scans"
                            title="No scans yet"
                            message="Open a site with a MikroTik gateway and run Scan for APs to detect access points and connected devices."
                            action="Open Sites"
                            :href="route('sites.index')" />
                    @else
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
                                    <th class="text-right py-3">Action</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($scanResults as $scanResult)
                                    <tr class="border-b">
                                        <td data-label="Scan ID" class="py-3 font-semibold">#{{ $scanResult->id }}</td>
                                        <td data-label="Site" class="py-3">{{ $scanResult->site?->name ?? 'N/A' }}</td>
                                        <td data-label="MikroTik" class="py-3">{{ $scanResult->mikrotikDevice?->name ?? 'N/A' }}</td>
                                        <td data-label="Type" class="py-3">{{ strtoupper($scanResult->scan_type) }}</td>
                                        <td data-label="Status" class="py-3">
                                            <x-ui.status-badge :status="$scanResult->scan_status" />
                                        </td>
                                        <td data-label="Devices" class="py-3">{{ $scanResult->detected_devices_count }}</td>
                                        <td data-label="Likely APs" class="py-3">{{ $scanResult->likely_aps_count }}</td>
                                        <td data-label="Faults" class="py-3">{{ $scanResult->fault_detections_count }}</td>
                                        <td data-label="Started" class="py-3">{{ $scanResult->started_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                                        <td data-label="Finished" class="py-3">{{ $scanResult->finished_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                                        <td data-label="Action" class="py-3 text-right">
                                            <a href="{{ route('scan-results.show', $scanResult) }}"
                                               class="text-indigo-600 hover:text-indigo-800 font-semibold">
                                                View result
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

            <x-ui.pagination :items="$scanResults" />
        </div>
    </div>
</x-app-layout>
