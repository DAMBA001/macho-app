<x-app-layout>
    @php
        $canRunOperationalActions = app(\App\Services\RolePermissionService::class)
            ->canRunOperationalActions(auth()->user());
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Chain diagnostics</p>
                <h2 class="macho-page-title mt-1">
                    {{ $chain->name }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    {{ $chain->site?->name ?? 'N/A' }} | Source: {{ $chain->mikrotikDevice?->name ?? 'N/A' }}
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <a href="{{ route('chains.index') }}"
                   class="macho-dark-action">
                    Back to Chains
                </a>

                @if ($canRunOperationalActions)
                    <a href="{{ route('chains.edit', $chain) }}"
                       class="macho-primary-action">
                        Edit Chain
                    </a>

                    <form method="POST" action="{{ route('chains.fault-check', $chain) }}">
                        @csrf

                        <button type="submit"
                                class="macho-dark-action">
                            Run Fault Check
                        </button>
                    </form>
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

            @if (session('error'))
                <div class="mb-4 p-4 bg-red-50 border border-red-200 text-red-800 rounded-md">
                    {{ session('error') }}
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">APs in Chain</p>
                    <p class="text-3xl font-bold text-gray-900">{{ $chain->nodes->count() }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Status</p>
                    <p class="text-2xl font-bold text-gray-900">{{ ucfirst($chain->status) }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Site</p>
                    <p class="text-lg font-bold text-gray-900">{{ $chain->site?->name ?? 'N/A' }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Source MikroTik</p>
                    <p class="text-lg font-bold text-gray-900">{{ $chain->mikrotikDevice?->name ?? 'N/A' }}</p>
                </div>
            </div>

            <div class="macho-card overflow-hidden mb-6">
                <div class="p-6">
                    @include('chains.partials.map', [
                        'chain' => $chain,
                        'latestFaultDetection' => $latestFaultDetection,
                    ])
                </div>
            </div>

            <div class="macho-card overflow-hidden mb-6">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Latest Fault Result</h3>
                            <p class="text-sm text-gray-500">
                                Based on the latest successful scan for this chain's site and MikroTik.
                            </p>
                        </div>

                        @if ($latestFaultDetection)
                            @if ($latestFaultDetection->fault_type === 'healthy')
                                <span class="px-3 py-1 bg-green-100 text-green-800 rounded text-sm font-semibold">
                                    Healthy
                                </span>
                            @else
                                <span class="px-3 py-1 bg-red-100 text-red-800 rounded text-sm font-semibold">
                                    Fault Detected
                                </span>
                            @endif
                        @endif
                    </div>

                    @if (! $latestFaultDetection)
                        <div class="p-4 bg-gray-50 text-gray-700 rounded-md text-sm">
                            No Fault Check has been run for this chain yet. Run Fault Check after a successful Scan for APs to analyze the likely break point.
                        </div>
                    @else
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                            <div>
                                <p class="text-gray-500">First Missing AP</p>
                                <p class="font-semibold">
                                    {{ $latestFaultDetection->firstMissingAp?->name ?? 'None' }}
                                </p>
                            </div>

                            <div>
                                <p class="text-gray-500">Last Working AP</p>
                                <p class="font-semibold">
                                    {{ $latestFaultDetection->lastWorkingAp?->name ?? 'None' }}
                                </p>
                            </div>

                            <div>
                                <p class="text-gray-500">Affected Downstream APs</p>
                                <p class="font-semibold">
                                    {{ $affectedAccessPoints->count() }}
                                </p>
                                @if ($affectedAccessPoints->count() > 0)
                                    <p class="mt-1 text-gray-700">
                                        {{ $affectedAccessPoints->pluck('name')->join(', ') }}
                                    </p>
                                @endif
                            </div>

                            <div>
                                <p class="text-gray-500">Suggested Action</p>
                                <p class="font-semibold">
                                    {{ $latestFaultDetection->suggested_action ?? 'N/A' }}
                                </p>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div class="lg:col-span-2 macho-card overflow-hidden">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h3 class="text-lg font-bold text-gray-900">Ordered AP Path</h3>
                                <p class="text-sm text-gray-500">
                                    Position 1 is closest to the MikroTik; higher positions are further downstream. Verify this against the physical cable or wireless backhaul path—scan confidence and MAC order do not establish topology.
                                </p>
                            </div>
                        </div>

                        @if ($chain->nodes->count() === 0)
                            <div class="text-center py-10 border border-dashed border-gray-300 rounded-lg">
                                <h4 class="font-semibold text-gray-900">No APs in this chain yet</h4>
                                <p class="text-gray-500 mt-2">
                                    Add confirmed APs from this site to build the upstream/downstream order for Fault Check.
                                </p>
                            </div>
                        @else
                            <div class="macho-table macho-table-stacked">
                                <table class="min-w-full text-sm">
                                    <thead>
                                    <tr class="border-b">
                                        <th class="text-left py-3">#</th>
                                        <th class="text-left py-3">AP Name</th>
                                        <th class="text-left py-3">MAC</th>
                                        <th class="text-left py-3">Status</th>
                                        <th class="text-left py-3">Location</th>
                                        <th class="text-right py-3">Action</th>
                                    </tr>
                                    </thead>

                                    <tbody>
                                    @foreach ($chain->nodes as $node)
                                        <tr class="border-b">
                                            <td data-label="#" class="py-3 font-semibold">{{ $node->position }}</td>

                                            <td data-label="AP Name" class="py-3 font-semibold">
                                                <a href="{{ route('access-points.show', $node->accessPoint) }}"
                                                   class="text-indigo-600 hover:text-indigo-800">
                                                    {{ $node->accessPoint?->name ?? 'Missing AP' }}
                                                </a>
                                            </td>

                                            <td data-label="MAC" class="py-3 font-mono">{{ $node->accessPoint?->mac_address ?? 'N/A' }}</td>

                                            <td data-label="Status" class="py-3">
                                                <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs">
                                                    {{ ucfirst($node->accessPoint?->status ?? 'unknown') }}
                                                </span>
                                            </td>

                                            <td data-label="Location" class="py-3">{{ $node->accessPoint?->location ?? 'N/A' }}</td>

                                            <td data-label="Action" class="py-3 text-right">
                                                @if ($canRunOperationalActions)
                                                    <form method="POST" action="{{ route('chains.nodes.destroy', [$chain, $node]) }}">
                                                        @csrf
                                                        @method('DELETE')

                                                        <button type="submit"
                                                                class="text-red-600 hover:text-red-800 font-semibold">
                                                            Remove
                                                        </button>
                                                    </form>
                                                @else
                                                    <span class="text-xs text-gray-500">Read only</span>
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

                <div class="macho-card">
                    <div class="p-6">
                        <h3 class="text-lg font-bold text-gray-900 mb-4">Add AP to Chain</h3>

                        <p class="mb-4 text-sm text-slate-600">Add the next physical hop only. Confirm its field location and upstream AP before saving; this order drives downstream fault analysis.</p>

                        @if (! $canRunOperationalActions)
                            <div class="p-4 bg-gray-50 text-gray-700 rounded-md text-sm">
                                This role has read-only access to chain maps.
                            </div>
                        @elseif ($availableAccessPoints->count() === 0)
                            <div class="p-4 bg-gray-50 text-gray-700 rounded-md text-sm">
                                No available confirmed APs for this site. Run Scan for APs, open the scan result, then confirm likely APs into inventory.
                            </div>
                        @else
                            <form method="POST" action="{{ route('chains.nodes.store', $chain) }}">
                                @csrf

                                <div>
                                    <x-input-label for="access_point_id" value="Confirmed AP" />
                                    <select id="access_point_id"
                                            name="access_point_id"
                                            class="mt-1 block w-full border-gray-300 rounded-md shadow-sm"
                                            required>
                                        <option value="">Select AP</option>
                                        @foreach ($availableAccessPoints as $accessPoint)
                                            <option value="{{ $accessPoint->id }}" @selected(is_scalar(old('access_point_id')) && (string) old('access_point_id') === (string) $accessPoint->id)>
                                                {{ $accessPoint->name }} — {{ $accessPoint->mac_address }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$errors->get('access_point_id')" class="mt-2" />
                                </div>

                                <div class="mt-4">
                                    <x-primary-button>
                                        Add AP
                                    </x-primary-button>
                                </div>
                            </form>
                        @endif

                        <div class="mt-6 border-t pt-4 text-sm">
                            <p class="text-gray-500">Description</p>
                            <p class="mt-1 text-gray-800">
                                {{ $chain->description ?: 'No notes added.' }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</x-app-layout>
