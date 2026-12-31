<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Report</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Fault Report</h2>
                <p class="mt-2 text-sm">Fault detections and suggested field actions.</p>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('reports.faults.csv') }}" class="macho-primary-action">Export CSV</a>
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
                            <th class="text-left py-3">Site</th>
                            <th class="text-left py-3">Chain</th>
                            <th class="text-left py-3">Severity</th>
                            <th class="text-left py-3">Status</th>
                            <th class="text-left py-3">Last working AP</th>
                            <th class="text-left py-3">First missing AP</th>
                            <th class="text-left py-3">Affected APs</th>
                            <th class="text-left py-3">Suggested action</th>
                            <th class="text-left py-3">Created</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse ($faultDetections as $faultDetection)
                            <tr class="border-b">
                                <td data-label="Site" class="py-3">{{ $faultDetection->site?->name ?? 'N/A' }}</td>
                                <td data-label="Chain" class="py-3 font-semibold">{{ $faultDetection->chain?->name ?? 'N/A' }}</td>
                                <td data-label="Severity" class="py-3"><x-ui.severity-badge :severity="$faultDetection->severity" /></td>
                                <td data-label="Status" class="py-3"><x-ui.status-badge :status="$faultDetection->status" /></td>
                                <td data-label="Last working AP" class="py-3">{{ $faultDetection->lastWorkingAp?->name ?? 'None' }}</td>
                                <td data-label="First missing AP" class="py-3">{{ $faultDetection->firstMissingAp?->name ?? 'None' }}</td>
                                <td data-label="Affected APs" class="py-3">{{ $faultDetection->affectedApCount() }}</td>
                                <td data-label="Suggested action" class="py-3">{{ $faultDetection->suggested_action ?? 'N/A' }}</td>
                                <td data-label="Created" class="py-3">{{ $faultDetection->created_at?->format('Y-m-d H:i') ?? 'N/A' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="py-10 text-center text-gray-500">
                                    No fault detections yet. Build an AP chain and run Fault Check after a successful scan.
                                </td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <x-ui.pagination :items="$faultDetections" />
        </div>
    </div>
</x-app-layout>
