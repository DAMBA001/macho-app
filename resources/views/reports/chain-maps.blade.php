<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Report</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Chain Map Report</h2>
                <p class="mt-2 text-sm">Visual gateway-to-AP chain maps.</p>
            </div>
            <a href="{{ route('reports.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Reports</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if ($chains->count() === 0)
                <x-ui.empty-state label="Chains"
                    title="No chains yet"
                    message="Confirm APs from a scan result, then build chains to see visual gateway-to-AP maps here." />
            @else
                <div class="space-y-5">
                    @foreach ($chains as $chain)
                        <div class="macho-card p-6">
                            <div class="flex items-start justify-between gap-4 mb-4">
                                <div>
                                    <h3 class="text-lg font-bold text-gray-900">{{ $chain->name }}</h3>
                                    <p class="text-sm text-gray-500">
                                        {{ $chain->site?->name ?? 'N/A' }} | Source: {{ $chain->mikrotikDevice?->name ?? 'N/A' }}
                                    </p>
                                </div>

                                <a href="{{ route('chains.show', $chain) }}" class="text-sm text-indigo-600 hover:text-indigo-800 font-semibold">Open chain</a>
                            </div>

                            @include('chains.partials.map', [
                                'chain' => $chain,
                                'latestFaultDetection' => $chain->latestFaultDetection,
                                'compact' => true,
                            ])
                        </div>
                    @endforeach
                </div>
            @endif

            <x-ui.pagination :items="$chains" />
        </div>
    </div>
</x-app-layout>
