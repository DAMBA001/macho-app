<x-app-layout>
    @php
        $canRunOperationalActions = app(\App\Services\RolePermissionService::class)
            ->canRunOperationalActions(auth()->user());
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Scan analysis</p>
                <h2 class="macho-page-title mt-1">
                    Scan Result
                </h2>
                <p class="mt-2 text-sm">
                    Site: {{ $site->name }} | MikroTik: {{ $device->name }} | Scan for APs detects access points and connected devices.
                </p>
            </div>

            <a href="{{ route('sites.show', $site) }}"
               class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                Back to Site
            </a>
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

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" class="mb-4" role="alert">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </x-ui.alert-banner>
            @endif

            @if (config('services.mikrotik.scanner_mode') === 'real')
                <div class="macho-alert macho-alert-warning mb-6">
                    <h3 class="font-black text-amber-950">Real-mode validation required</h3>
                    <p class="mt-2 text-sm text-amber-900">
                        Treat this scan as field evidence, not confirmed topology. Before confirming an AP, compare the router identity, gateway counts, MAC address, device location, and physical installation. A confidence score identifies a candidate; it does not prove AP role or upstream/downstream order.
                    </p>
                </div>
            @endif

            <div class="mb-3">
                <h3 class="macho-section-title">Gateway Health</h3>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Gateway Status</p>
                    <p class="text-2xl font-bold text-green-700">
                        {{ ucfirst($gatewayHealth?->status ?? 'unknown') }}
                    </p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">CPU Usage</p>
                    <p class="text-2xl font-bold text-gray-900">
                        {{ $gatewayHealth?->cpu_usage_percent ?? 0 }}%
                    </p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Memory Used</p>
                    <p class="text-2xl font-bold text-gray-900">
                        {{ $gatewayHealth?->memory_used_percent ?? 0 }}%
                    </p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Uptime</p>
                    <p class="text-2xl font-bold text-gray-900">
                        {{ $gatewayHealth?->uptime ?? 'N/A' }}
                    </p>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Detected Devices</p>
                    <p class="text-3xl font-bold text-gray-900">{{ $detectedDevices->count() }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Likely APs</p>
                    <p class="text-3xl font-bold text-indigo-700">{{ $likelyAps->count() }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Client Devices</p>
                    <p class="text-3xl font-bold text-gray-900">{{ $clients->count() }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Scan Type</p>
                    <p class="text-xl font-bold text-gray-900">{{ strtoupper($scanResult->scan_type) }}</p>
                </div>
            </div>

            <div class="macho-card overflow-hidden mb-6">
                <div class="p-6">
                    <h3 class="text-lg font-bold text-gray-900 mb-4">Gateway Details</h3>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                        <div>
                            <p class="text-gray-500">Router Identity</p>
                            <p class="font-semibold">{{ $gatewayHealth?->router_identity ?? 'N/A' }}</p>
                        </div>

                        <div>
                            <p class="text-gray-500">Board Name</p>
                            <p class="font-semibold">{{ $gatewayHealth?->board_name ?? 'N/A' }}</p>
                        </div>

                        <div>
                            <p class="text-gray-500">RouterOS Version</p>
                            <p class="font-semibold">{{ $gatewayHealth?->routeros_version ?? 'N/A' }}</p>
                        </div>

                        <div>
                            <p class="text-gray-500">DHCP Leases</p>
                            <p class="font-semibold">{{ $gatewayHealth?->dhcp_lease_count ?? 0 }}</p>
                        </div>

                        <div>
                            <p class="text-gray-500">ARP Entries</p>
                            <p class="font-semibold">{{ $gatewayHealth?->arp_count ?? 0 }}</p>
                        </div>

                        <div>
                            <p class="text-gray-500">Interfaces</p>
                            <p class="font-semibold">{{ $gatewayHealth?->interface_count ?? 0 }}</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="macho-card overflow-hidden mb-6">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Fault Detection</h3>
                            <p class="text-sm text-gray-500">
                                Chain health results created from this scan.
                            </p>
                        </div>

                        <a href="{{ route('faults.index') }}"
                           class="text-sm text-indigo-600 hover:text-indigo-800 font-semibold">
                            View all faults
                        </a>
                    </div>

                    @if ($faultDetections->count() === 0)
                        <div class="p-4 bg-gray-50 text-gray-700 rounded-md text-sm">
                            No chain fault checks were created for this scan. Build an AP chain, then run Fault Check from the chain page to analyze likely break points.
                        </div>
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Chain</th>
                                    <th class="text-left py-3">Result</th>
                                    <th class="text-left py-3">First Missing AP</th>
                                    <th class="text-left py-3">Last Working AP</th>
                                    <th class="text-left py-3">Affected</th>
                                    <th class="text-right py-3">Action</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($faultDetections as $faultDetection)
                                    <tr class="border-b">
                                        <td data-label="Chain" class="py-3 font-semibold">{{ $faultDetection->chain?->name ?? 'N/A' }}</td>

                                        <td data-label="Result" class="py-3">
                                            @if ($faultDetection->fault_type === 'healthy')
                                                <x-ui.status-badge status="healthy" />
                                            @else
                                                <x-ui.status-badge :status="$faultDetection->fault_type" />
                                            @endif
                                        </td>

                                        <td data-label="First Missing AP" class="py-3">{{ $faultDetection->firstMissingAp?->name ?? 'None' }}</td>

                                        <td data-label="Last Working AP" class="py-3">{{ $faultDetection->lastWorkingAp?->name ?? 'None' }}</td>

                                        <td data-label="Affected" class="py-3">{{ $faultDetection->affectedApCount() }}</td>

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

            <div class="macho-card overflow-hidden mb-6">
                <div class="p-6">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Fault location intelligence</h3>
                            <p class="text-sm text-gray-500">
                                Stored-data insight from historical observations and this scan. These are conservative hints for what to check first, not automatic alerts.
                            </p>
                        </div>
                        <span class="macho-badge border-slate-200 bg-slate-50 text-slate-600">{{ $networkFaultEvents->count() }} insight{{ $networkFaultEvents->count() === 1 ? '' : 's' }}</span>
                    </div>

                    @if ($networkFaultEvents->isEmpty())
                        <x-ui.empty-state label="Fault intelligence" title="No fault intelligence for this scan" message="No stable infrastructure disappearance pattern was found in stored evidence for this scan." />
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Severity</th>
                                    <th class="text-left py-3">Scope</th>
                                    <th class="text-left py-3">Interface</th>
                                    <th class="text-left py-3">Suspected Device</th>
                                    <th class="text-left py-3">Affected</th>
                                    <th class="text-left py-3">Summary</th>
                                    <th class="text-left py-3">Recommendation</th>
                                    <th class="text-left py-3">First</th>
                                    <th class="text-left py-3">Last</th>
                                </tr>
                                </thead>
                                <tbody>
                                @foreach ($networkFaultEvents as $event)
                                    <tr class="border-b align-top">
                                        <td data-label="Severity" class="py-3"><x-ui.severity-badge :severity="$event->severity" /></td>
                                        <td data-label="Scope" class="py-3">{{ ucfirst(str_replace('_', ' ', $event->suspected_scope ?? 'unknown')) }}</td>
                                        <td data-label="Interface" class="py-3">{{ $event->suspected_interface ?: 'N/A' }}</td>
                                        <td data-label="Suspected Device" class="py-3">
                                            <p class="font-semibold">{{ $event->suspected_device_hostname ?: 'N/A' }}</p>
                                            @if ($event->suspected_device_mac)
                                                <p class="macho-id mt-1 text-xs">{{ $event->suspected_device_mac }}</p>
                                            @endif
                                        </td>
                                        <td data-label="Affected" class="py-3">{{ $event->affected_observation_count }}</td>
                                        <td data-label="Summary" class="py-3 max-w-xs">{{ $event->summary }}</td>
                                        <td data-label="Recommendation" class="py-3 max-w-xs">{{ $event->recommendation }}</td>
                                        <td data-label="First" class="py-3 text-slate-600">{{ $event->first_detected_at?->diffForHumans() ?? 'Unknown' }}</td>
                                        <td data-label="Last" class="py-3 text-slate-600">{{ $event->last_detected_at?->diffForHumans() ?? 'Unknown' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <div class="macho-card overflow-hidden mb-6">
                <div class="p-6">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Historical device observations</h3>
                            <p class="text-sm text-gray-500">
                                Repeated sightings from saved scan results help identify stable infrastructure over time. These observations are evidence only and still require field verification.
                            </p>
                        </div>
                        <span class="macho-badge border-slate-200 bg-slate-50 text-slate-600">{{ $deviceObservations->count() }} tracked</span>
                    </div>

                    @if ($deviceObservations->isEmpty())
                        <x-ui.empty-state label="Device history" title="No observations yet" message="Ingest this scan result to start historical device learning without running a new MikroTik scan." />
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">MAC</th>
                                    <th class="text-left py-3">Hostname / Vendor</th>
                                    <th class="text-left py-3">Latest IP</th>
                                    <th class="text-left py-3">Bridge Interface</th>
                                    <th class="text-left py-3">Seen</th>
                                    <th class="text-left py-3">First Seen</th>
                                    <th class="text-left py-3">Last Seen</th>
                                    <th class="text-left py-3">Band</th>
                                    <th class="text-left py-3">Category</th>
                                </tr>
                                </thead>
                                <tbody>
                                @foreach ($deviceObservations as $observation)
                                    <tr class="border-b">
                                        <td data-label="MAC" class="macho-id py-3 font-semibold">{{ $observation->mac_address }}</td>
                                        <td data-label="Hostname / Vendor" class="py-3">
                                            <p class="font-semibold">{{ $observation->hostname ?: 'No hostname' }}</p>
                                            <p class="mt-1 text-xs text-slate-500">{{ $observation->vendor ?: 'Unknown vendor' }}</p>
                                        </td>
                                        <td data-label="Latest IP" class="py-3 macho-id">{{ $observation->ip_address ?: 'No IP' }}</td>
                                        <td data-label="Bridge Interface" class="py-3">{{ $observation->bridge_interface ?: 'Unknown' }}</td>
                                        <td data-label="Seen" class="py-3 font-semibold">{{ $observation->seen_count }}</td>
                                        <td data-label="First Seen" class="py-3 text-slate-600">{{ $observation->first_seen_at?->diffForHumans() ?? 'Unknown' }}</td>
                                        <td data-label="Last Seen" class="py-3 text-slate-600">{{ $observation->last_seen_at?->diffForHumans() ?? 'Unknown' }}</td>
                                        <td data-label="Band" class="py-3">
                                            <span class="macho-badge border-slate-200 bg-slate-50 text-slate-700">{{ $observation->confidence_band ?? 'N/A' }}</span>
                                        </td>
                                        <td data-label="Category" class="py-3">{{ ucfirst(str_replace('_', ' ', $observation->device_category ?? 'unknown')) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Detected Devices</h3>
                            <p class="text-sm text-gray-500">
                                Candidate confidence is explainable, not topology proof. Confirm only physical APs or CPEs after matching MAC, IP, and location; do not confirm phones, laptops, or router-mode devices.
                            </p>
                        </div>
                    </div>

                    @php
                        $groupLabels = [
                            'high_confidence_aps' => ['High-confidence AP candidates', 'Likely AP'],
                            'medium_confidence_aps' => ['Medium-confidence AP candidates', 'Possible AP'],
                            'low_confidence_review' => ['Low-confidence infrastructure signals', 'Review'],
                            'clients' => ['Clients', 'Client'],
                            'routers' => ['Routers / gateway-like devices', 'Router'],
                            'unknown' => ['Unknown devices', 'Unknown'],
                            'ignored' => ['Ignored devices', 'Ignored'],
                        ];
                    @endphp

                    @if ($detectedDevices->isEmpty())
                        <x-ui.empty-state label="Scan results" title="No devices were detected" message="Check MikroTik reachability and bridge visibility, then run Scan for APs again." />
                    @else
                    @foreach ($groupLabels as $groupKey => [$groupTitle, $badgeLabel])
                        @php($groupDevices = $deviceGroups[$groupKey])
                        @if ($groupDevices->isNotEmpty())
                            @php($isLowReviewGroup = $groupKey === 'low_confidence_review')
                            <section class="{{ $loop->first ? '' : 'mt-7 border-t border-slate-100 pt-6' }}">
                                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                    <h4 class="font-black text-slate-900">{{ $groupTitle }}</h4>
                                    <span class="macho-badge border-slate-200 bg-slate-50 text-slate-600">{{ $groupDevices->count() }} device{{ $groupDevices->count() === 1 ? '' : 's' }}</span>
                                </div>
                                <div class="macho-table macho-table-stacked">
                                    <table class="min-w-full text-sm">
                            <thead>
                            <tr class="border-b">
                                <th class="text-left py-3">MAC Address</th>
                                <th class="text-left py-3">Vendor</th>
                                <th class="text-left py-3">Confidence</th>
                                <th class="text-left py-3">Why</th>
                                <th class="text-left py-3">IP</th>
                                <th class="text-right py-3">Action</th>
                            </tr>
                            </thead>

                            <tbody>
                            @foreach ($groupDevices as $detectedDevice)
                                @php($rawEvidence = $rawDeviceEvidence->get(strtoupper($detectedDevice->mac_address), []))
                                @php($bridgePort = $rawEvidence['bridge_interface'] ?? null)
                                @php($confidenceBand = $detectedDevice->confidence_score >= 70 ? 'High' : ($detectedDevice->confidence_score >= 50 ? 'Medium' : 'Low'))
                                @php($needsFieldVerification = in_array($detectedDevice->device_category, ['likely_ap', 'possible_ap'], true) || $isLowReviewGroup)
                                <tr class="border-b">
                                    <td data-label="MAC Address" class="macho-id py-3 font-semibold">
                                        {{ $detectedDevice->mac_address }}
                                    </td>

                                    <td data-label="Vendor" class="py-3">
                                        <p class="font-semibold">{{ $detectedDevice->vendor ?? 'Unknown' }}</p>
                                        @if ($detectedDevice->dhcp_hostname)
                                            <p class="mt-1 text-xs text-slate-500">{{ $detectedDevice->dhcp_hostname }}</p>
                                        @endif
                                    </td>

                                    <td data-label="Confidence" class="py-3">
                                        <span class="font-black text-slate-900">{{ $detectedDevice->confidence_score }}%</span>
                                        <span class="ml-1 text-xs text-slate-500">{{ $confidenceBand }} · {{ $badgeLabel }}</span>
                                        @if ($needsFieldVerification)
                                            <p class="mt-1 text-xs font-semibold text-amber-700">Needs field verification</p>
                                        @endif
                                    </td>

                                    <td data-label="Why" class="py-3">
                                        <div class="flex max-w-md flex-wrap gap-1.5">
                                            @foreach (($detectedDevice->detection_reasons ?? []) as $reason)
                                                <span class="rounded-full bg-cyan-50 px-2 py-1 text-xs font-semibold text-cyan-800">{{ $reason }}</span>
                                            @endforeach
                                            @foreach (($detectedDevice->detection_warnings ?? []) as $warning)
                                                <span class="rounded-full bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-900">{{ $warning }}</span>
                                            @endforeach
                                        </div>
                                    </td>

                                    <td data-label="IP" class="py-3">
                                        <span class="macho-id">{{ $detectedDevice->dhcp_ip ?? $detectedDevice->arp_ip ?? 'No IP' }}</span>
                                        @if ($bridgePort)
                                            <p class="mt-1 text-xs text-slate-500">Bridge port: {{ $bridgePort }}</p>
                                        @endif
                                    </td>

                                    <td data-label="Action" class="py-3 text-right">
                                        @if ($canRunOperationalActions && ! $detectedDevice->ignored && in_array($detectedDevice->device_category, ['likely_ap', 'possible_ap'], true))
                                            <div class="macho-table-actions">
                                                <form method="POST" action="{{ route('detected-devices.confirm-ap', $detectedDevice) }}">
                                                    @csrf

                                                    <button type="submit"
                                                            class="macho-primary-action px-3 py-2 text-xs">
                                                        Confirm AP
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('detected-devices.ignore', $detectedDevice) }}">
                                                    @csrf

                                                    <button type="submit"
                                                            class="macho-secondary-action px-3 py-2 text-xs">
                                                        Ignore
                                                    </button>
                                                </form>
                                            </div>
                                        @elseif ($detectedDevice->ignored || $detectedDevice->device_category === 'ignored')
                                            <span class="text-gray-400 text-xs">Ignored</span>
                                        @else
                                            <span class="text-gray-400 text-xs">Not an AP candidate</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                                </div>
                            </section>
                        @endif
                    @endforeach
                    @endif

                </div>
            </div>

        </div>
    </div>
</x-app-layout>
