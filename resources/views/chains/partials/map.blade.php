@php
    $fault = $latestFaultDetection ?? $chain->latestFaultDetection ?? null;
    $affectedApIds = collect($fault?->affected_ap_ids_json ?? [])->map(fn ($id) => (int) $id);
    $firstMissingApId = $fault?->first_missing_ap_id ? (int) $fault->first_missing_ap_id : null;
    $hasOpenFault = $fault && $fault->fault_type !== 'healthy' && $fault->status === 'open';
    $compact = $compact ?? false;
@endphp

<div class="space-y-5">
    @if (! $compact)
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="macho-section-title">Path telemetry</p>
                <h3 class="mt-1 text-xl font-black tracking-tight text-slate-950">Network Map</h3>
                <p class="text-sm text-gray-500">
                    Gateway-to-AP path used by Fault Check to identify likely break points.
                </p>
            </div>

            @if ($hasOpenFault)
                <x-ui.status-badge status="open">Fault Path</x-ui.status-badge>
            @elseif ($fault)
                <x-ui.status-badge status="healthy">Healthy Path</x-ui.status-badge>
            @endif
        </div>
    @endif

    @if ($hasOpenFault && $fault->firstMissingAp)
        <div class="macho-alert macho-alert-danger">
            <span class="font-semibold">Likely break point: {{ $fault->firstMissingAp->name }}.</span>
            Downstream APs may be unreachable because they depend on this AP.
        </div>
    @endif

    <div class="macho-chain-map-scroll macho-grid-depth overflow-x-auto rounded-2xl border border-slate-200 bg-slate-950 p-4 shadow-inner shadow-slate-900/30" aria-label="Physical AP chain map from gateway to downstream APs">
        <div class="macho-chain-map-flow flex min-w-max items-stretch gap-4 pb-1">
            <div class="macho-chain-map-node w-60 rounded-2xl border border-violet-300/30 bg-gradient-to-br from-cyan-400/20 via-slate-950 to-violet-900/30 p-5 text-white shadow-xl shadow-violet-950/30">
                <p class="text-[11px] font-black uppercase tracking-[.18em] text-cyan-200">Gateway</p>
                <p class="mt-2 font-black">{{ $chain->mikrotikDevice?->name ?? 'MikroTik Gateway' }}</p>
                <p class="mt-1 text-xs text-gray-300">{{ $chain->mikrotikDevice?->host ?? 'No host' }}</p>
                <p class="mt-2 text-xs">
                    {{ ucfirst($chain->mikrotikDevice?->status ?? 'unknown') }}
                </p>
            </div>

            @foreach ($chain->nodes as $node)
                @php
                    $ap = $node->accessPoint;
                    $isFaultPoint = $ap && $firstMissingApId === (int) $ap->id;
                    $isAffected = $ap && $affectedApIds->contains((int) $ap->id);
                    $nodeClasses = 'border-gray-200 bg-white text-gray-900';
                    $badgeClasses = 'bg-gray-100 text-gray-700';
                    $pathLabel = 'Working';

                    if ($hasOpenFault && $isFaultPoint) {
                        $nodeClasses = 'border-red-400 bg-red-50 text-red-950';
                        $badgeClasses = 'bg-red-100 text-red-800';
                        $pathLabel = 'Likely fault point';
                    } elseif ($hasOpenFault && $isAffected) {
                        $nodeClasses = 'border-yellow-400 bg-yellow-50 text-yellow-950';
                        $badgeClasses = 'bg-yellow-100 text-yellow-800';
                        $pathLabel = 'Affected downstream';
                    } elseif ($fault) {
                        $nodeClasses = 'border-green-300 bg-green-50 text-green-950';
                        $badgeClasses = 'bg-green-100 text-green-800';
                        $pathLabel = 'Healthy / working';
                    }
                @endphp

                <div class="macho-chain-map-arrow flex items-center text-2xl font-black text-cyan-300" aria-hidden="true"><span class="sr-only">-&gt;</span><svg class="h-8 w-10" viewBox="0 0 40 20"><path class="macho-network-link" d="M2 10h30m-7-6 7 6-7 6" fill="none" stroke="currentColor" stroke-width="2" /></svg></div>

                <div class="macho-chain-map-node w-64 rounded-2xl border-2 {{ $nodeClasses }} p-5 shadow-lg shadow-slate-950/20">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="text-[11px] font-black uppercase tracking-[.14em] text-gray-500">AP node {{ $node->position }}</p>
                            <p class="mt-1 font-black">{{ $ap?->name ?? 'Missing AP record' }}</p>
                        </div>

                        <span class="rounded-full px-2 py-1 {{ $badgeClasses }} text-[10px] font-black uppercase tracking-wide">
                            {{ $pathLabel }}
                        </span>
                    </div>

                    <p class="mt-2 text-xs font-mono">{{ $ap?->mac_address ?? 'N/A' }}</p>
                    <p class="mt-1 text-xs">{{ ucfirst($ap?->status ?? 'unknown') }}</p>

                    @if (! $compact)
                        <p class="mt-2 text-xs text-gray-600">
                            {{ $ap?->location ?: 'No location set' }}
                        </p>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    @if ($chain->nodes->count() === 0)
        <x-ui.empty-state label="Chain path"
            title="No APs are in this chain yet"
            message="Add confirmed APs in upstream/downstream order so Fault Check can analyze this path." />
    @endif
    <div class="flex flex-wrap gap-3 text-xs font-bold text-slate-500"><span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-emerald-400"></i>Healthy path</span><span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-amber-400"></i>Affected downstream</span><span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-red-500"></i>Likely fault point</span></div>
</div>
