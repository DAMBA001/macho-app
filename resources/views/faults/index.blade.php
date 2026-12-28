<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Fault operations</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Faults
                </h2>
                <p class="mt-2 text-sm">
                    Recent chain fault detections across your account.
                </p>
            </div>

            <a href="{{ route('chains.index') }}"
               class="macho-primary-action">
                View Chains
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    @if ($faultDetections->count() === 0)
                        <x-ui.empty-state label="Faults"
                            title="No fault detections yet"
                            message="Build a chain, add confirmed APs, then run Fault Check from the chain page to analyze the likely break point."
                            action="Open Chains"
                            :href="route('chains.index')" />
                    @else
                        <div class="macho-table macho-table-stacked overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50">
                                <tr class="border-b">
                                    <th class="text-left py-3">Site</th>
                                    <th class="text-left py-3">Chain</th>
                                    <th class="text-left py-3">Severity / Status</th>
                                    <th class="text-left py-3">First Missing AP</th>
                                    <th class="text-left py-3">Affected APs</th>
                                    <th class="text-left py-3">Created</th>
                                    <th class="text-right py-3">Action</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($faultDetections as $faultDetection)
                                    <tr class="border-b">
                                        <td data-label="Site" class="py-3">{{ $faultDetection->site?->name ?? 'N/A' }}</td>

                                        <td data-label="Chain" class="py-3 font-semibold">{{ $faultDetection->chain?->name ?? 'N/A' }}</td>

                                        <td data-label="Severity / Status" class="py-3">
                                            <span class="inline-flex flex-wrap gap-1">
                                                <x-ui.severity-badge :severity="$faultDetection->severity" />
                                                <x-ui.status-badge :status="$faultDetection->status" />
                                            </span>
                                        </td>

                                        <td data-label="First Missing AP" class="py-3">{{ $faultDetection->firstMissingAp?->name ?? 'None' }}</td>

                                        <td data-label="Affected APs" class="py-3">{{ $faultDetection->affectedApCount() }}</td>

                                        <td data-label="Created" class="py-3">{{ $faultDetection->created_at->diffForHumans() }}</td>

                                        <td data-label="Action" class="py-3 text-right">
                                            @if ($faultDetection->chain)
                                                <a href="{{ route('chains.show', $faultDetection->chain) }}"
                                                   class="text-indigo-600 hover:text-indigo-800 font-semibold">
                                                    View Chain
                                                </a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <x-ui.pagination :items="$faultDetections" />
        </div>
    </div>
</x-app-layout>
