<x-app-layout>
    @php
        $rolePermissions = app(\App\Services\RolePermissionService::class);
        $canManageOperationalData = $rolePermissions->canManageOperationalData(auth()->user());
        $canRunOperationalActions = $rolePermissions->canRunOperationalActions(auth()->user());
        $scannerMode = config('services.mikrotik.scanner_mode', 'mock');
        $singleMikrotik = $site->mikrotikDevices->count() === 1 ? $site->mikrotikDevices->first() : null;
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Site command view</p>
                <h2 class="macho-page-title mt-1">
                    {{ $site->name }}
                </h2>
                <p class="mt-2 text-sm">
                    {{ $site->location ?? 'No location set' }}
                </p>
            </div>

            <div class="flex gap-2">
                <a href="{{ route('sites.index') }}"
                   class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                    Back to Sites
                </a>

                @if ($canManageOperationalData)
                    <a href="{{ route('sites.edit', $site) }}"
                       class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                        Edit Site
                    </a>
                    <a href="{{ route('mikrotik-devices.create', $site) }}"
                       class="macho-primary-action">
                        Add MikroTik
                    </a>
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

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" class="mb-4" role="alert">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">MikroTiks</p>
                    <p class="text-3xl font-black text-slate-950">{{ $site->mikrotikDevices->count() }}</p>
                </div>

                <a href="{{ route('access-points.index', ['site' => $site->id]) }}"
                   class="macho-kpi block">
                    <p class="text-sm text-gray-500">Confirmed APs</p>
                    <p class="text-3xl font-bold">{{ $site->accessPoints->count() }}</p>
                    <p class="mt-2 text-xs text-indigo-600 font-semibold">Open AP inventory -></p>
                </a>

                <a href="{{ route('chains.index', ['site' => $site->id]) }}"
                   class="macho-kpi block">
                    <p class="text-sm text-gray-500">Chains</p>
                    <p class="text-3xl font-bold">{{ $site->chains->count() }}</p>
                    <p class="mt-2 text-xs text-indigo-600 font-semibold">Open chains -></p>
                </a>
            </div>

            @php
                $canOpenSetupStep = fn (array $step) => match ($step['key'] ?? null) {
                    'mikrotik_added' => $canManageOperationalData,
                    'chain_created' => $canRunOperationalActions,
                    default => true,
                };
            @endphp

            <div class="macho-card mb-6">
                <div class="p-6">
                    <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-4">
                        <div>
                                <h3 class="text-lg font-bold text-gray-900">Site Setup Status</h3>
                                <p class="mt-1 text-sm text-gray-500">
                                    {{ $siteSetupProgress['completed'] }}/{{ $siteSetupProgress['total'] }} complete for this site.
                            </p>
                        </div>

                        <div class="md:text-right">
                            <p class="text-3xl font-bold text-gray-900">{{ $siteSetupProgress['percentage'] }}%</p>
                            @if ($canOpenSetupStep($siteSetupProgress['next_action']))
                            <a href="{{ $siteSetupProgress['next_action']['url'] }}"
                               class="mt-1 inline-block text-sm text-indigo-600 hover:text-indigo-800 font-semibold">
                                {{ $siteSetupProgress['next_action']['action'] }}
                            </a>
                            @endif
                        </div>
                    </div>

                    <x-ui.progress-bar class="mt-4" :value="$siteSetupProgress['percentage']" />

                    <div class="mt-5 grid grid-cols-1 md:grid-cols-3 gap-3">
                        @foreach ($siteSetupProgress['steps'] as $step)
                            @php
                                $stepTag = $canOpenSetupStep($step) ? 'a' : 'div';
                            @endphp
                            <{{ $stepTag }} @if ($stepTag === 'a') href="{{ $step['url'] }}" @endif
                               class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50/60 p-4 {{ $stepTag === 'a' ? 'hover:bg-cyan-50/50' : '' }}">
                                <span class="font-semibold text-gray-900">{{ $step['label'] }}</span>

                                @if ($step['completed'])
                                    <x-ui.status-badge status="completed" />
                                @else
                                    <x-ui.status-badge status="pending" />
                                @endif
                            </{{ $stepTag }}>
                        @endforeach
                    </div>
                </div>
            </div>

            <div id="mikrotik-gateways" class="macho-card overflow-hidden">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-lg font-bold text-gray-900">MikroTik Gateways</h3>
                                @if ($scannerMode === 'real')
                                    <span class="px-2 py-1 bg-green-100 text-green-800 rounded text-xs font-semibold">
                                        Real read-only scanner mode
                                    </span>
                                @else
                                    <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs font-semibold">
                                        Mock scanner mode
                                    </span>
                                @endif
                            </div>
                            <p class="text-sm text-gray-500">
                                Test Connection checks whether a MikroTik is reachable. Scan for APs detects access points and connected devices. Continuous monitoring scans eligible MikroTiks automatically by plan and raises in-app alerts; external notifications are planned but not connected yet.
                            </p>
                        </div>

                        <div class="flex gap-2">
                            @if ($canRunOperationalActions && $singleMikrotik)
                                <form method="POST" action="{{ route('mikrotik-devices.free-scan', [$site, $singleMikrotik]) }}">
                                    @csrf

                                    <button type="submit"
                                            class="macho-primary-action">
                                        Scan for APs
                                    </button>
                                </form>
                            @elseif ($canRunOperationalActions && $site->mikrotikDevices->count() > 1)
                                <a href="#mikrotik-gateways"
                                   class="macho-secondary-action">
                                    Choose gateway row
                                </a>
                            @endif

                            @if ($canManageOperationalData)
                                <a href="{{ route('mikrotik-devices.create', $site) }}"
                                   class="macho-secondary-action">
                                    Add MikroTik
                                </a>
                            @endif
                        </div>
                    </div>

                    @if ($site->mikrotikDevices->count() === 0)
                        @if ($canManageOperationalData)
                            <x-ui.empty-state label="Gateways"
                                title="No MikroTik added yet"
                                message="Add your main MikroTik gateway, then use Test Connection before running Scan for APs."
                                action="Add First MikroTik"
                                :href="route('mikrotik-devices.create', $site)" />
                        @else
                            <x-ui.empty-state label="Gateways"
                                title="No MikroTik added yet"
                                message="Ask an owner or admin to add the first gateway before scans can run." />
                        @endif
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Name</th>
                                    <th class="text-left py-3">Actions</th>
                                    <th class="text-left py-3">Host</th>
                                    <th class="text-left py-3">Connection</th>
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-left py-3">Monitoring</th>
                                    <th class="text-left py-3">Last Scan</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($site->mikrotikDevices as $device)
                                    <tr class="border-b">
                                        <td data-label="Name" class="py-3 font-semibold">{{ $device->name }}</td>

                                        <td data-label="Actions" class="py-3">
                                            @if ($canRunOperationalActions)
                                                <div class="flex gap-2">
                                                    <form method="POST" action="{{ route('mikrotik-devices.test', [$site, $device]) }}">
                                                        @csrf

                                                    <button type="submit"
                                                            class="px-3 py-2 bg-gray-900 text-white rounded-md text-xs font-semibold hover:bg-black">
                                                        Test Connection
                                                    </button>
                                                    </form>

                                                    <form method="POST" action="{{ route('mikrotik-devices.free-scan', [$site, $device]) }}">
                                                        @csrf

                                                    <button type="submit"
                                                            class="px-3 py-2 bg-indigo-600 text-white rounded-md text-xs font-semibold hover:bg-indigo-700">
                                                        Scan for APs
                                                    </button>
                                                    </form>

                                                    @if ($canManageOperationalData)
                                                        <a href="{{ route('mikrotik-devices.edit', [$site, $device]) }}"
                                                           class="px-3 py-2 bg-gray-100 text-gray-800 border border-gray-300 rounded-md text-xs font-semibold hover:bg-gray-200">
                                                            Edit
                                                        </a>
                                                    @endif
                                                </div>
                                            @else
                                                <span class="text-xs text-gray-500">Read only</span>
                                            @endif
                                        </td>

                                        <td data-label="Host" class="py-3">
                                            {{ $device->host }}:{{ $device->ssh_port }}
                                        </td>

                                        <td data-label="Connection" class="py-3">
                                            {{ strtoupper($device->connection_type) }}
                                        </td>

                                        <td data-label="Status" class="py-3">
                                            @if ($device->status === 'online')
                                                <x-ui.status-badge status="online" />
                                            @elseif ($device->status === 'offline')
                                                <x-ui.status-badge status="offline" />
                                            @else
                                                <x-ui.status-badge :status="$device->status" />
                                            @endif
                                        </td>

                                        <td data-label="Monitoring" class="py-3 min-w-72">
                                            <div class="space-y-2">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    @if ($device->monitoring_enabled)
                                                        <span class="px-2 py-1 bg-green-100 text-green-800 rounded text-xs font-semibold">
                                                            Enabled
                                                        </span>
                                                    @else
                                                        <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs font-semibold">
                                                            Disabled
                                                        </span>
                                                    @endif

                                                    <span class="text-xs text-gray-500">
                                                        Every {{ $device->scan_interval_minutes ?? 60 }} minutes
                                                    </span>
                                                </div>

                                                <p class="text-xs text-gray-500">
                                                    Next: {{ $device->next_scheduled_scan_at ? $device->next_scheduled_scan_at->diffForHumans() : 'Not scheduled' }} · Alerts appear in-app first.
                                                </p>

                                                @if (! $canManageOperationalData)
                                                    <span class="text-xs text-gray-500">Owner/admin only</span>
                                                @elseif (! $continuousMonitoringAllowed)
                                                    <a href="{{ route('billing.index') }}"
                                                       class="text-xs text-indigo-600 hover:text-indigo-800 font-semibold">
                                                        Upgrade to enable monitoring
                                                    </a>
                                                @else
                                                    <div class="flex flex-wrap gap-2">
                                                        @if ($device->monitoring_enabled)
                                                            <form method="POST" action="{{ route('mikrotik-devices.monitoring.update', [$site, $device]) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <input type="hidden" name="monitoring_action" value="disable">

                                                                <button type="submit"
                                                                        class="px-3 py-2 bg-gray-100 text-gray-800 border border-gray-300 rounded-md text-xs font-semibold hover:bg-gray-200">
                                                                    Disable
                                                                </button>
                                                            </form>
                                                        @else
                                                            <form method="POST" action="{{ route('mikrotik-devices.monitoring.update', [$site, $device]) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <input type="hidden" name="monitoring_action" value="enable">
                                                                <input type="hidden" name="scan_interval_minutes" value="{{ $device->scan_interval_minutes ?? 60 }}">

                                                                <button type="submit"
                                                                        class="px-3 py-2 bg-green-600 text-white rounded-md text-xs font-semibold hover:bg-green-700">
                                                                    Enable
                                                                </button>
                                                            </form>
                                                        @endif

                                                        <form method="POST" action="{{ route('mikrotik-devices.monitoring.update', [$site, $device]) }}" class="flex gap-2">
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="hidden" name="monitoring_action" value="update_interval">

                                                            <select name="scan_interval_minutes" aria-label="Scan interval for {{ $device->name }}"
                                                                    class="border-gray-300 rounded-md text-xs">
                                                                @foreach ([15 => '15 min', 30 => '30 min', 60 => '60 min', 360 => '6 hours', 720 => '12 hours', 1440 => '24 hours'] as $minutes => $label)
                                                                    <option value="{{ $minutes }}" @selected((int) ($device->scan_interval_minutes ?? 60) === $minutes)>
                                                                        {{ $label }}
                                                                    </option>
                                                                @endforeach
                                                            </select>

                                                            <button type="submit"
                                                                    class="px-3 py-2 bg-gray-900 text-white rounded-md text-xs font-semibold hover:bg-black">
                                                                Update
                                                            </button>
                                                        </form>
                                                    </div>
                                                @endif
                                            </div>
                                        </td>

                                        <td data-label="Last Scan" class="py-3">
                                            {{ $device->last_scan_at ? $device->last_scan_at->diffForHumans() : 'Never' }}
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            @if ($site->mikrotikDevices->count() > 0)
                <div id="scheduled-pull-monitoring" class="macho-card overflow-hidden mt-6">
                    <div class="p-6">
                        <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h3 class="text-lg font-bold text-gray-900">Scheduled Pull Monitoring</h3>
                                <p class="text-sm text-gray-500">
                                    Scheduled pull monitoring uses the existing read-only scanner only when the app server can reach the gateway.
                                    If the router is behind NAT or a private LAN, Push Snapshot Monitoring is better for constant history.
                                    Viewing this page does not contact the router.
                                </p>
                            </div>
                            <span class="macho-badge border-slate-200 bg-slate-50 text-slate-700">Read-only pull</span>
                        </div>

                        <div class="space-y-5">
                            @foreach ($site->mikrotikDevices as $device)
                                @php
                                    $latestPullScan = $device->scanResults()->where('scan_type', 'scheduled_pull')->latest()->first();
                                    $recentPullRuns = $device->pullMonitoringRuns()->with('scanResult')->latest('started_at')->limit(5)->get();
                                @endphp

                                <div class="rounded-lg border border-slate-200 p-4">
                                    <div class="flex flex-col gap-3 xl:flex-row xl:items-start xl:justify-between">
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h4 class="font-bold text-slate-950">{{ $device->name }}</h4>
                                                @if ($device->pull_monitoring_enabled)
                                                    <span class="px-2 py-1 bg-green-100 text-green-800 rounded text-xs font-semibold">Pull enabled</span>
                                                @else
                                                    <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs font-semibold">Pull disabled</span>
                                                @endif
                                                <span class="text-xs text-slate-500">Every {{ $device->pull_monitoring_interval_minutes ?? 60 }} minutes</span>
                                            </div>
                                            <p class="mt-1 text-xs text-slate-500">
                                                Last run: {{ $device->pull_monitoring_last_run_at?->diffForHumans() ?? 'Never' }} ·
                                                Next run: {{ $device->pull_monitoring_next_run_at?->diffForHumans() ?? 'Not scheduled' }} ·
                                                Last status: {{ $device->pull_monitoring_last_status ? ucfirst($device->pull_monitoring_last_status) : 'None' }} ·
                                                Consecutive failures: {{ $device->pull_monitoring_consecutive_failures ?? 0 }}
                                            </p>
                                            @if ($device->pull_monitoring_last_error)
                                                <p class="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                                    {{ $device->pull_monitoring_last_error }}
                                                </p>
                                            @endif
                                            @if ($latestPullScan)
                                                <a href="{{ route('scan-results.show', $latestPullScan) }}" class="mt-2 inline-flex text-xs font-semibold text-indigo-600 hover:text-indigo-800">
                                                    Latest scheduled pull scan #{{ $latestPullScan->id }}
                                                </a>
                                            @endif
                                        </div>

                                        @if ($canManageOperationalData && ! $continuousMonitoringAllowed)
                                            <p class="text-xs font-semibold text-slate-600">Upgrade to enable scheduled pull monitoring</p>
                                        @elseif ($canManageOperationalData)
                                            <div class="flex flex-wrap gap-2">
                                                <form method="POST" action="{{ route('mikrotik-devices.pull-monitoring.update', [$site, $device]) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="pull_action" value="enable">
                                                    <input type="hidden" name="pull_monitoring_interval_minutes" value="{{ $device->pull_monitoring_interval_minutes ?? 60 }}">
                                                    <button type="submit" class="px-3 py-2 bg-green-600 text-white rounded-md text-xs font-semibold hover:bg-green-700">
                                                        Enable scheduled pull
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('mikrotik-devices.pull-monitoring.update', [$site, $device]) }}" class="flex gap-2">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="pull_action" value="update_interval">
                                                    <select name="pull_monitoring_interval_minutes" aria-label="Pull monitoring interval for {{ $device->name }}" class="border-gray-300 rounded-md text-xs">
                                                        @foreach ([15 => '15 min', 30 => '30 min', 60 => '60 min', 360 => '6 hours', 1440 => '24 hours'] as $minutes => $label)
                                                            <option value="{{ $minutes }}" @selected((int) ($device->pull_monitoring_interval_minutes ?? 60) === $minutes)>
                                                                {{ $label }}
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                    <button type="submit" class="px-3 py-2 bg-gray-900 text-white rounded-md text-xs font-semibold hover:bg-black">
                                                        Update
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('mikrotik-devices.pull-monitoring.update', [$site, $device]) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="pull_action" value="disable">
                                                    <button type="submit" class="px-3 py-2 bg-gray-100 text-gray-800 border border-gray-300 rounded-md text-xs font-semibold hover:bg-gray-200">
                                                        Disable scheduled pull
                                                    </button>
                                                </form>
                                            </div>
                                        @endif
                                    </div>

                                    @if ($showDeploymentDetails)
                                    <div class="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
                                        <h5 class="text-sm font-bold text-slate-900">Safe dry-run test</h5>
                                        <p class="mt-1 text-sm text-slate-500">
                                            Dry-run checks what would happen without contacting the MikroTik router.
                                        </p>
                                        <div class="mt-3 grid gap-3 lg:grid-cols-2">
                                            <label class="block">
                                                <span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Scheduled batch dry run</span>
                                                <input
                                                    type="text"
                                                    readonly
                                                    value="php artisan macho:run-pull-monitoring --limit=10 --dry-run"
                                                    class="w-full rounded-md border border-slate-300 bg-white px-3 py-2 font-mono text-xs text-slate-800"
                                                >
                                            </label>
                                            <label class="block">
                                                <span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">This gateway dry run</span>
                                                <input
                                                    type="text"
                                                    readonly
                                                    value="php artisan macho:pull-monitor-device {{ $device->id }} --dry-run"
                                                    class="w-full rounded-md border border-slate-300 bg-white px-3 py-2 font-mono text-xs text-slate-800"
                                                >
                                            </label>
                                        </div>
                                    </div>
                                    @endif

                                    <div class="mt-4">
                                        <h5 class="text-sm font-bold text-slate-900">Scheduled pull monitoring runs</h5>
                                        @if ($recentPullRuns->isEmpty())
                                            <x-ui.empty-state label="Pull monitoring" title="No pull runs yet" message="Enable scheduled pull monitoring and runs will appear here." />
                                        @else
                                            <div class="macho-table macho-table-stacked mt-2">
                                                <table class="min-w-full text-xs">
                                                    <thead>
                                                    <tr class="border-b">
                                                        <th class="py-2 pr-3 text-left">Time</th>
                                                        <th class="py-2 pr-3 text-left">Status</th>
                                                        <th class="py-2 pr-3 text-left">Duration</th>
                                                        <th class="py-2 pr-3 text-left">Devices</th>
                                                        <th class="py-2 pr-3 text-left">AP Candidates</th>
                                                        <th class="py-2 pr-3 text-left">Error</th>
                                                        <th class="py-2 pr-3 text-left">Scan</th>
                                                    </tr>
                                                    </thead>
                                                    <tbody>
                                                    @foreach ($recentPullRuns as $run)
                                                        <tr class="border-b">
                                                            <td data-label="Time" class="py-2 pr-3">{{ $run->started_at?->diffForHumans() ?? 'Unknown' }}</td>
                                                            <td data-label="Status" class="py-2 pr-3">{{ ucfirst($run->status) }}</td>
                                                            <td data-label="Duration" class="py-2 pr-3">{{ $run->duration_ms !== null ? $run->duration_ms . ' ms' : 'N/A' }}</td>
                                                            <td data-label="Devices" class="py-2 pr-3">{{ $run->detected_device_count ?? 'N/A' }}</td>
                                                            <td data-label="AP Candidates" class="py-2 pr-3">{{ $run->ap_candidate_count ?? 'N/A' }}</td>
                                                            <td data-label="Error" class="py-2 pr-3">{{ $run->error_message ? \Illuminate\Support\Str::limit($run->error_message, 80) : 'None' }}</td>
                                                            <td data-label="Scan" class="py-2 pr-3">
                                                                @if ($run->scanResult)
                                                                    <a href="{{ route('scan-results.show', $run->scanResult) }}" class="font-semibold text-indigo-600 hover:text-indigo-800">Open</a>
                                                                @else
                                                                    N/A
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
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            @if ($site->mikrotikDevices->count() > 0)
                <div id="push-snapshot-monitoring" class="macho-card overflow-hidden mt-6">
                    <div class="p-6">
                        <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h3 class="text-lg font-bold text-gray-900">Push Snapshot Monitoring</h3>
                                <p class="text-sm text-gray-500">
                                    A manually installed RouterOS script can POST read-only snapshots here every 5 to 15 minutes. MACHO APP stores the snapshot and updates historical device observations without changing router configuration.
                                </p>
                            </div>
                            <span class="macho-badge border-cyan-200 bg-cyan-50 text-cyan-700">Read-only push</span>
                        </div>

                        @if ($showDeploymentDetails && $deploymentReadiness)
                        @php
                            $deploymentBadgeStatus = match ($deploymentReadiness['status'] ?? 'not_ready') {
                                'ready' => 'healthy',
                                'warning' => 'warning',
                                default => 'failed',
                            };
                            $deploymentChecks = collect($deploymentReadiness['checks'] ?? []);
                            $publicUrlCheck = $deploymentChecks->firstWhere('key', 'public_app_url');
                            $httpsCheck = $deploymentChecks->firstWhere('key', 'https');
                            $schedulerRequirement = $deploymentChecks->firstWhere('key', 'scheduler_requirement');
                            $queueRequirement = $deploymentChecks->firstWhere('key', 'queue_worker_requirement');
                            $appEnvCheck = $deploymentChecks->firstWhere('key', 'app_env');
                            $appDebugCheck = $deploymentChecks->firstWhere('key', 'app_debug');
                            $deploymentDocsCheck = $deploymentChecks->firstWhere('key', 'deployment_docs');
                        @endphp

                        <section class="mb-5 rounded-lg border border-slate-200 bg-slate-50 p-4">
                            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                <div>
                                    <h4 class="text-sm font-bold text-slate-950">Public HTTPS deployment readiness</h4>
                                    <p class="mt-1 text-xs text-slate-600">
                                        Local 127.0.0.1 is okay for development only. Field MikroTik push monitoring requires public HTTPS; after deployment, update APP_URL and use the generated endpoint from the deployed app.
                                    </p>
                                </div>
                                <x-ui.status-badge :status="$deploymentBadgeStatus">{{ ucfirst(str_replace('_', ' ', $deploymentReadiness['status'] ?? 'not_ready')) }}</x-ui.status-badge>
                            </div>

                            <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">APP_URL</p>
                                    <p class="mt-1 break-all font-mono text-xs text-slate-800">{{ $deploymentReadiness['app_url'] ?? config('app.url') }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ $publicUrlCheck['title'] ?? 'APP_URL status unknown' }}</p>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">HTTPS</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $httpsCheck['title'] ?? 'HTTPS status unknown' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ $httpsCheck['message'] ?? '' }}</p>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Scheduler</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $schedulerRequirement['title'] ?? 'Scheduler requirement' }}</p>
                                    <p class="mt-1 font-mono text-xs text-slate-500">* * * * * php /path/to/artisan schedule:run</p>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Queue worker</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $queueRequirement['title'] ?? 'Queue worker requirement' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ $queueRequirement['message'] ?? 'Run a supervised worker if queues are enabled.' }}</p>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">APP_ENV</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $appEnvCheck['title'] ?? 'APP_ENV status unknown' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ $appEnvCheck['message'] ?? '' }}</p>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">APP_DEBUG</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $appDebugCheck['title'] ?? 'APP_DEBUG status unknown' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ $appDebugCheck['message'] ?? '' }}</p>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3 md:col-span-2">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">VPS runbook</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $deploymentDocsCheck['title'] ?? 'Deployment docs status unknown' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">Reference docs/VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md and docs/PRODUCTION_ENV_CHECKLIST.md before field rollout.</p>
                                </div>
                            </div>

                            <div class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3">
                                <p class="text-sm font-bold text-amber-950">Next recommended action</p>
                                <p class="mt-1 text-xs text-amber-900">{{ $deploymentReadiness['next_action'] ?? 'Deploy to public HTTPS, then rotate the push token from the deployed app.' }}</p>
                                <p class="mt-2 text-xs text-amber-900">Public HTTPS deployment must happen before field MikroTik push trial. Regenerate/rotate the push token after deployment, then copy scripts only from the deployed HTTPS app.</p>
                            </div>

                            <div class="mt-3 grid gap-3 lg:grid-cols-2">
                                <div class="rounded-md border border-cyan-200 bg-cyan-50 p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-cyan-800">Production smoke test</p>
                                    <p class="mt-1 text-xs text-cyan-900">Run this on the deployed VPS after `.env`, migrations, build assets, scheduler, and queue worker are configured.</p>
                                    <p class="mt-2 break-all rounded bg-white px-3 py-2 font-mono text-xs text-cyan-950">php artisan macho:production-smoke-test</p>
                                </div>
                                <div class="rounded-md border border-cyan-200 bg-cyan-50 p-3">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-cyan-800">Deployment checklist summary</p>
                                    <p class="mt-1 text-xs text-cyan-900">Use Ubuntu VPS, Nginx, PHP-FPM, Composer, npm build, database migrations, HTTPS certificate, scheduler cron, Supervisor queue worker, writable logs/storage, and backups.</p>
                                </div>
                            </div>

                            <div class="mt-3 grid gap-3 lg:grid-cols-2">
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <h5 class="text-xs font-bold uppercase tracking-wide text-slate-600">Before deployment</h5>
                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                        @foreach (($deploymentReadiness['production_checklist'] ?? []) as $item)
                                            <li>{{ $item }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                                <div class="rounded-md border border-slate-200 bg-white p-3">
                                    <h5 class="text-xs font-bold uppercase tracking-wide text-slate-600">Before field MikroTik</h5>
                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                        @foreach (($deploymentReadiness['field_mikrotik_checklist'] ?? []) as $item)
                                            <li>{{ $item }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            </div>
                        </section>
                        @endif

                        <div class="space-y-5">
                            @foreach ($site->mikrotikDevices as $device)
                                @php
                                    $tokenForThisDevice = session('push_token_device_id') === $device->id ? session('push_token_once') : null;
                                    $scriptBundle = $routerOsPushScripts[$device->id] ?? [];
                                    $pushReadiness = $pushReadinessResults[$device->id] ?? null;
                                    $pushReadinessBadgeStatus = match ($pushReadiness['status'] ?? 'not_ready') {
                                        'ready' => 'healthy',
                                        'warning' => 'warning',
                                        default => 'failed',
                                    };
                                    $fieldTrialSummary = $pushFieldTrialSummaries[$device->id] ?? null;
                                    $fieldTrial = $fieldTrialSummary['trial'] ?? null;
                                    $fieldTrialStatus = $fieldTrial?->status ?? 'not_started';
                                    $fieldTrialBadgeStatus = match ($fieldTrialStatus) {
                                        'ready', 'heartbeat_verified', 'full_snapshot_verified', 'completed' => 'healthy',
                                        'failed', 'rolled_back' => 'failed',
                                        default => 'warning',
                                    };
                                    $fieldTrialChecklist = $fieldTrialSummary['checklist'] ?? [];
                                    $fieldTrialQuality = $fieldTrialSummary['latest_snapshot_quality'] ?? [
                                        'mode' => 'none',
                                        'counts' => ['interfaces' => 0, 'bridge_hosts' => 0, 'arp_entries' => 0, 'dhcp_leases' => 0],
                                    ];
                                    $fieldTrialSnapshot = $fieldTrialSummary['latest_snapshot'] ?? null;
                                    $endpointUrl = $scriptBundle['endpoint_url'] ?? route('api.mikrotik.snapshots.store', $device);
                                    $recentPushSnapshots = $device->pushSnapshots()->latest('received_at')->limit(5)->get();
                                @endphp

                                <div class="rounded-lg border border-slate-200 p-4">
                                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h4 class="font-bold text-slate-950">{{ $device->name }}</h4>
                                                @if ($device->push_enabled)
                                                    <span class="px-2 py-1 bg-green-100 text-green-800 rounded text-xs font-semibold">Push enabled</span>
                                                @else
                                                    <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs font-semibold">Push disabled</span>
                                                @endif
                                            </div>
                                            <p class="mt-1 text-xs text-slate-500">
                                                Last push: {{ $device->last_push_seen_at?->diffForHumans() ?? 'Never' }} · Source IP: {{ $device->last_push_ip ?: 'Unknown' }}
                                            </p>
                                            <p class="mt-2 text-xs text-slate-500">
                                                Endpoint URL. The MikroTik must be able to reach this address.
                                            </p>
                                            <p class="mt-2 break-all rounded-md bg-slate-50 px-3 py-2 font-mono text-xs text-slate-700">
                                                {{ $endpointUrl }}
                                            </p>
                                        </div>

                                        @if ($canManageOperationalData && ! $continuousMonitoringAllowed)
                                            <p class="text-xs font-semibold text-slate-600">Upgrade to enable push monitoring</p>
                                        @elseif ($canManageOperationalData)
                                            <div class="flex flex-wrap gap-2">
                                                <form method="POST" action="{{ route('mikrotik-devices.push-monitoring.update', [$site, $device]) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="push_action" value="enable">
                                                    <button type="submit" class="px-3 py-2 bg-green-600 text-white rounded-md text-xs font-semibold hover:bg-green-700">
                                                        Enable / Generate Token
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('mikrotik-devices.push-monitoring.update', [$site, $device]) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="push_action" value="rotate">
                                                    <button type="submit" class="px-3 py-2 bg-gray-900 text-white rounded-md text-xs font-semibold hover:bg-black">
                                                        Rotate Token
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('mikrotik-devices.push-monitoring.update', [$site, $device]) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="push_action" value="disable">
                                                    <button type="submit" class="px-3 py-2 bg-gray-100 text-gray-800 border border-gray-300 rounded-md text-xs font-semibold hover:bg-gray-200">
                                                        Disable
                                                    </button>
                                                </form>
                                            </div>
                                        @endif
                                    </div>

                                    @if ($tokenForThisDevice)
                                        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3">
                                            <p class="text-sm font-bold text-amber-900">Copy this token now. It is shown only once.</p>
                                            <p class="mt-2 break-all rounded-md bg-white px-3 py-2 font-mono text-xs text-amber-950">{{ $tokenForThisDevice }}</p>
                                        </div>
                                    @endif

                                    @if ($pushReadiness)
                                        <section class="mt-4 rounded-lg border border-slate-200 bg-white p-4">
                                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                                <div>
                                                    <h5 class="text-sm font-bold text-slate-900">Field deployment readiness</h5>
                                                    <p class="mt-1 text-xs text-slate-500">
                                                        Local readiness checks only. This does not contact the MikroTik or test the public internet path.
                                                    </p>
                                                </div>
                                                <x-ui.status-badge :status="$pushReadinessBadgeStatus">{{ $pushReadiness['label'] }}</x-ui.status-badge>
                                            </div>

                                            <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Endpoint reachability</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ collect($pushReadiness['checks'])->firstWhere('key', 'endpoint_reachability')['title'] ?? 'Unknown' }}</p>
                                                    <p class="mt-1 text-xs text-slate-500">{{ collect($pushReadiness['checks'])->firstWhere('key', 'endpoint_reachability')['message'] ?? '' }}</p>
                                                </div>
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">HTTPS</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ collect($pushReadiness['checks'])->firstWhere('key', 'https')['title'] ?? 'Unknown' }}</p>
                                                    <p class="mt-1 text-xs text-slate-500">{{ collect($pushReadiness['checks'])->firstWhere('key', 'https')['message'] ?? '' }}</p>
                                                </div>
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Push token</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ collect($pushReadiness['checks'])->firstWhere('key', 'push_token')['title'] ?? 'Unknown' }}</p>
                                                    <p class="mt-1 text-xs text-slate-500">{{ collect($pushReadiness['checks'])->firstWhere('key', 'token_rotation')['title'] ?? 'Token rotation check pending' }}</p>
                                                </div>
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Last push seen</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ $pushReadiness['last_push_seen_at']?->diffForHumans() ?? 'Never' }}</p>
                                                    <p class="mt-1 text-xs text-slate-500">Source IP: {{ $pushReadiness['last_push_source_ip'] ?: 'Unknown' }}</p>
                                                </div>
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Snapshot quality</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-900">{{ ucfirst($pushReadiness['snapshot_quality']['mode']) }} evidence</p>
                                                    <p class="mt-1 text-xs text-slate-500">{{ $pushReadiness['recent_snapshot_count'] }} recent snapshot(s); bridge {{ $pushReadiness['snapshot_quality']['counts']['bridge_hosts'] }}, ARP {{ $pushReadiness['snapshot_quality']['counts']['arp_entries'] }}, DHCP {{ $pushReadiness['snapshot_quality']['counts']['dhcp_leases'] }}.</p>
                                                </div>
                                                <div class="rounded-md border border-cyan-200 bg-cyan-50 p-3">
                                                    <p class="text-xs font-semibold uppercase tracking-wide text-cyan-800">Next recommended action</p>
                                                    <p class="mt-1 text-sm font-semibold text-cyan-950">{{ $pushReadiness['next_action'] }}</p>
                                                </div>
                                            </div>

                                            <div class="macho-table macho-table-stacked mt-4">
                                                <table class="min-w-full text-xs">
                                                    <thead>
                                                    <tr class="border-b">
                                                        <th class="py-2 pr-3 text-left">Check</th>
                                                        <th class="py-2 pr-3 text-left">Status</th>
                                                        <th class="py-2 pr-3 text-left">What it means</th>
                                                    </tr>
                                                    </thead>
                                                    <tbody>
                                                    @foreach ($pushReadiness['checks'] as $check)
                                                        <tr class="border-b">
                                                            <td data-label="Check" class="py-2 pr-3 font-semibold text-slate-900">{{ $check['title'] }}</td>
                                                            <td data-label="Status" class="py-2 pr-3">
                                                                <x-ui.status-badge :status="$check['status'] === 'pass' ? 'healthy' : ($check['status'] === 'warn' ? 'warning' : 'failed')">{{ ucfirst($check['status']) }}</x-ui.status-badge>
                                                            </td>
                                                            <td data-label="What it means" class="py-2 pr-3 text-slate-600">{{ $check['message'] }}</td>
                                                        </tr>
                                                    @endforeach
                                                    </tbody>
                                                </table>
                                            </div>

                                            <div class="mt-4 grid gap-3 lg:grid-cols-3">
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <h6 class="text-xs font-bold uppercase tracking-wide text-slate-600">Before going to site</h6>
                                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                                        @if ($showDeploymentDetails)
                                                            <li>Deploy MACHO APP to a public HTTPS URL and set APP_URL to that domain.</li>
                                                        @endif
                                                        <li>Confirm the snapshot endpoint is reachable from outside your LAN.</li>
                                                        <li>Generate or rotate the push token, copy it once, and start with heartbeat.</li>
                                                        <li>Use a 5 to 15 minute interval and keep rollback steps ready.</li>
                                                    </ul>
                                                </div>
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <h6 class="text-xs font-bold uppercase tracking-wide text-slate-600">At site</h6>
                                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                                        <li>Paste the reviewed script manually on the MikroTik.</li>
                                                        <li>Run it once manually and confirm the snapshot appears here.</li>
                                                        <li>Add the scheduler manually only after the heartbeat is stable.</li>
                                                        <li>For RB951-class hardware, start small and watch CPU/memory.</li>
                                                    </ul>
                                                </div>
                                                <div class="rounded-md border border-slate-200 bg-slate-50 p-3">
                                                    <h6 class="text-xs font-bold uppercase tracking-wide text-slate-600">Rollback</h6>
                                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                                        <li>Disable the scheduler manually on the MikroTik.</li>
                                                        <li>Disable push monitoring in MACHO APP.</li>
                                                        <li>Rotate the token if it was exposed.</li>
                                                        <li>Keep historical snapshots for troubleshooting.</li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </section>
                                    @endif

                                    <section class="mt-4 rounded-lg border border-cyan-200 bg-cyan-50 p-4">
                                        <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                            <div>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <h5 class="text-sm font-bold text-cyan-950">Push monitoring field trial</h5>
                                                    <x-ui.status-badge :status="$fieldTrialBadgeStatus">{{ ucfirst(str_replace('_', ' ', $fieldTrialStatus)) }}</x-ui.status-badge>
                                                </div>
                                                <p class="mt-1 text-xs text-cyan-900">
                                                    Local field-trial tracker only. Viewing this page and using these controls does not contact the MikroTik, install scripts, create schedulers, or run scans.
                                                </p>
                                            </div>

                                            @if ($canManageOperationalData)
                                                <div class="flex flex-wrap gap-2">
                                                    <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                        @csrf
                                                        @method('PATCH')
                                                        <input type="hidden" name="trial_action" value="create">
                                                        <button type="submit" class="rounded-md bg-cyan-700 px-3 py-2 text-xs font-semibold text-white hover:bg-cyan-800">Create / reset trial</button>
                                                    </form>
                                                    <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                        @csrf
                                                        @method('PATCH')
                                                        <input type="hidden" name="trial_action" value="preflight">
                                                        <button type="submit" class="rounded-md border border-cyan-300 bg-white px-3 py-2 text-xs font-semibold text-cyan-900 hover:bg-cyan-100">Mark preflight reviewed</button>
                                                    </form>
                                                </div>
                                            @endif
                                        </div>

                                        <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Public app URL</p>
                                                <p class="mt-1 break-all font-mono text-xs text-slate-700">{{ $fieldTrial?->public_app_url ?? config('app.url') }}</p>
                                            </div>
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Endpoint reminder</p>
                                                <p class="mt-1 break-all font-mono text-xs text-slate-700">{{ $fieldTrial?->endpoint_url ?? $endpointUrl }}</p>
                                            </div>
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Planned interval</p>
                                                <p class="mt-1 text-sm font-semibold text-slate-900">{{ $fieldTrial?->planned_interval_minutes ?? 10 }} minutes</p>
                                                <p class="mt-1 text-xs text-slate-500">Use 5 to 15 minutes after heartbeat is stable.</p>
                                            </div>
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Script mode</p>
                                                <p class="mt-1 text-sm font-semibold text-slate-900">{{ ucfirst(str_replace('_', ' ', $fieldTrial?->script_mode ?? 'heartbeat')) }}</p>
                                                <p class="mt-1 text-xs text-slate-500">Start with heartbeat; test full snapshot only after manual review.</p>
                                            </div>
                                        </div>

                                        <div class="mt-3 grid gap-3 lg:grid-cols-3">
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Stored evidence</p>
                                                <p class="mt-1 text-sm font-semibold text-slate-900">{{ ucfirst(str_replace('_', ' ', $fieldTrialQuality['mode'])) }} snapshot</p>
                                                <p class="mt-1 text-xs text-slate-500">
                                                    Latest snapshot: {{ $fieldTrialSnapshot?->id ? '#' . $fieldTrialSnapshot->id : 'None' }}.
                                                    Interfaces {{ $fieldTrialQuality['counts']['interfaces'] ?? 0 }},
                                                    bridge {{ $fieldTrialQuality['counts']['bridge_hosts'] ?? 0 }},
                                                    ARP {{ $fieldTrialQuality['counts']['arp_entries'] ?? 0 }},
                                                    DHCP {{ $fieldTrialQuality['counts']['dhcp_leases'] ?? 0 }}.
                                                </p>
                                            </div>
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Verification stamps</p>
                                                <p class="mt-1 text-xs text-slate-600">Preflight: {{ $fieldTrial?->preflight_passed_at?->diffForHumans() ?? 'Not reviewed' }}</p>
                                                <p class="mt-1 text-xs text-slate-600">Heartbeat: {{ $fieldTrial?->heartbeat_verified_at?->diffForHumans() ?? 'Not verified' }}</p>
                                                <p class="mt-1 text-xs text-slate-600">Full snapshot: {{ $fieldTrial?->full_snapshot_verified_at?->diffForHumans() ?? 'Not verified' }}</p>
                                            </div>
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <p class="text-xs font-semibold uppercase tracking-wide text-cyan-700">Local vs field</p>
                                                <p class="mt-1 text-xs text-slate-600">
                                                    127.0.0.1 and private LAN URLs are local only. A field MikroTik must reach this endpoint from its gateway. If the router is behind NAT or a private LAN, push monitoring is better for constant history than scheduled pull.
                                                </p>
                                            </div>
                                        </div>

                                        @if ($fieldTrial?->last_error)
                                            <div class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-xs font-semibold text-red-800">
                                                {{ $fieldTrial->last_error }}
                                            </div>
                                        @endif

                                        <div class="mt-4 grid gap-4 xl:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]">
                                            <div class="rounded-md border border-cyan-200 bg-white p-3">
                                                <h6 class="text-xs font-bold uppercase tracking-wide text-cyan-800">Field checklist</h6>
                                                <div class="mt-2 space-y-2">
                                                    @foreach ($fieldTrialChecklist as $item)
                                                        <div class="flex flex-col gap-2 rounded-md border border-slate-200 bg-slate-50 p-2 sm:flex-row sm:items-center sm:justify-between">
                                                            <div>
                                                                <p class="text-xs font-semibold text-slate-900">{{ $item['label'] }}</p>
                                                                <p class="mt-1 text-xs text-slate-500">{{ ($item['complete'] ?? false) ? 'Done' : 'Open' }}</p>
                                                            </div>
                                                            <div class="flex items-center gap-2">
                                                                <x-ui.status-badge :status="($item['complete'] ?? false) ? 'healthy' : 'warning'">{{ ($item['complete'] ?? false) ? 'Done' : 'Open' }}</x-ui.status-badge>
                                                                @if ($canManageOperationalData)
                                                                    <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                                        @csrf
                                                                        @method('PATCH')
                                                                        <input type="hidden" name="trial_action" value="checklist">
                                                                        <input type="hidden" name="checklist_key" value="{{ $item['key'] }}">
                                                                        <input type="hidden" name="checklist_complete" value="{{ ($item['complete'] ?? false) ? 0 : 1 }}">
                                                                        <button type="submit" class="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                                                            {{ ($item['complete'] ?? false) ? 'Reopen' : 'Mark done' }}
                                                                        </button>
                                                                    </form>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>

                                            <div class="space-y-3">
                                                <section class="rounded-md border border-cyan-200 bg-white p-3">
                                                    <h6 class="text-xs font-bold uppercase tracking-wide text-cyan-800">Safe verification controls</h6>
                                                    <p class="mt-1 text-xs text-slate-600">These buttons inspect local database evidence only. They do not contact the MikroTik.</p>
                                                    @if ($canManageOperationalData)
                                                        <div class="mt-3 flex flex-wrap gap-2">
                                                            <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <input type="hidden" name="trial_action" value="heartbeat">
                                                                <button type="submit" class="rounded-md bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-700">Verify heartbeat</button>
                                                            </form>
                                                            <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <input type="hidden" name="trial_action" value="full_snapshot">
                                                                <button type="submit" class="rounded-md bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-black">Verify full snapshot</button>
                                                            </form>
                                                            <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <input type="hidden" name="trial_action" value="rollback">
                                                                <button type="submit" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-100">Mark rollback</button>
                                                            </form>
                                                            <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}">
                                                                @csrf
                                                                @method('PATCH')
                                                                <input type="hidden" name="trial_action" value="complete">
                                                                <button type="submit" class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-700 hover:bg-emerald-100">Mark completed</button>
                                                            </form>
                                                        </div>
                                                    @endif
                                                </section>

                                                <section class="rounded-md border border-cyan-200 bg-white p-3">
                                                    <h6 class="text-xs font-bold uppercase tracking-wide text-cyan-800">Field trial runbook</h6>
                                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                                        <li>Before travel, confirm the public HTTPS URL and endpoint are reachable from outside the LAN.</li>
                                                        <li>At site, paste the reviewed read-only heartbeat script manually and run it once.</li>
                                                        <li>Verify heartbeat here from the stored snapshot before adding any optional scheduler.</li>
                                                        <li>For RB951-class routers, keep intervals conservative and watch CPU/memory.</li>
                                                        <li>Rollback by manually disabling the router scheduler, disabling push monitoring here, and rotating the token if needed.</li>
                                                    </ul>
                                                </section>

                                                <section class="rounded-md border border-cyan-200 bg-white p-3">
                                                    <h6 class="text-xs font-bold uppercase tracking-wide text-cyan-800">Trial notes</h6>
                                                    @if ($canManageOperationalData)
                                                        <form method="POST" action="{{ route('mikrotik-devices.push-field-trial.update', [$site, $device]) }}" class="mt-2">
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="hidden" name="trial_action" value="notes">
                                                            <textarea name="notes" aria-label="Trial notes for {{ $device->name }}" rows="4" class="w-full rounded-md border-slate-300 text-sm" placeholder="Field observations, rollback notes, or operator handoff">{{ old('notes', $fieldTrial?->notes) }}</textarea>
                                                            <button type="submit" class="mt-2 rounded-md border border-cyan-300 bg-white px-3 py-2 text-xs font-semibold text-cyan-900 hover:bg-cyan-100">Save notes</button>
                                                        </form>
                                                    @else
                                                        <p class="mt-1 whitespace-pre-line text-xs text-slate-600">{{ $fieldTrial?->notes ?: 'No notes saved yet.' }}</p>
                                                    @endif
                                                </section>
                                            </div>
                                        </div>
                                    </section>

                                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                                        <div>
                                            <div class="space-y-4">
                                                <section>
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <h5 class="text-sm font-bold text-slate-900">Basic heartbeat script</h5>
                                                        <span class="macho-badge border-emerald-200 bg-emerald-50 text-emerald-700">Safe default</span>
                                                    </div>
                                                    <p class="mt-1 text-xs text-slate-500">Safest and smallest read-only script. Start here, then move to the full snapshot only after manual review.</p>
                                                    <textarea readonly aria-label="Basic heartbeat script" class="mt-2 h-64 w-full rounded-md border-slate-300 bg-slate-950 p-3 font-mono text-xs text-slate-100">{{ $scriptBundle['basic_script'] ?? '' }}</textarea>
                                                </section>

                                                <section>
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <h5 class="text-sm font-bold text-slate-900">RouterOS v7 full snapshot script</h5>
                                                        <span class="macho-badge border-amber-200 bg-amber-50 text-amber-700">Beta / manual review</span>
                                                    </div>
                                                    <p class="mt-1 text-xs text-slate-500">Collects read-only interface, bridge host, ARP, and DHCP lease evidence for historical observations. This has not been field-tested from this screen yet.</p>
                                                    <textarea readonly aria-label="RouterOS v7 full snapshot script" class="mt-2 h-96 w-full rounded-md border-slate-300 bg-slate-950 p-3 font-mono text-xs text-slate-100">{{ $scriptBundle['full_script'] ?? '' }}</textarea>
                                                </section>

                                                <section>
                                                    <h5 class="text-sm font-bold text-slate-900">Optional scheduler example</h5>
                                                    <p class="mt-1 text-xs text-slate-500">Manual only. Recommended push interval is 5 to 15 minutes. MACHO APP never creates this scheduler on the router.</p>
                                                    <textarea readonly aria-label="Optional scheduler example" class="mt-2 h-24 w-full rounded-md border-slate-300 bg-slate-50 p-3 font-mono text-xs text-slate-700">{{ $scriptBundle['scheduler_snippet'] ?? '' }}</textarea>
                                                </section>
                                            </div>
                                        </div>

                                        <div>
                                            <div class="mb-4 space-y-4">
                                                <section class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                                                    <h5 class="text-sm font-bold text-slate-900">Security notes</h5>
                                                    <ul class="mt-2 space-y-1 text-xs text-slate-600">
                                                        <li>The app does not auto-install RouterOS scripts or schedulers.</li>
                                                        <li>Token is shown only once. If it was lost or exposed, rotate the token and copy the new script.</li>
                                                        <li>The stored token hash is never displayed; generated scripts use {{ $scriptBundle['token_placeholder'] ?? 'TOKEN_PLACEHOLDER' }} when no one-time token is available.</li>
                                                        <li>Scripts are read-only evidence collectors, but the operator must still review before pasting.</li>
                                                    </ul>
                                                </section>

                                                <section class="rounded-lg border border-cyan-200 bg-cyan-50 p-3">
                                                    <h5 class="text-sm font-bold text-cyan-950">Troubleshooting notes</h5>
                                                    <ul class="mt-2 space-y-1 text-xs text-cyan-900">
                                                        <li>Use heartbeat first to confirm reachability.</li>
                                                        <li>The MikroTik must reach this app over the endpoint URL shown above.</li>
                                                        <li>For local testing, use the safe fake push command instead of contacting a physical router.</li>
                                                        <li>If public hosting changes, rotate the token and paste the regenerated script.</li>
                                                    </ul>
                                                </section>
                                            </div>

                                            <h5 class="text-sm font-bold text-slate-900">Recent push snapshots</h5>
                                            <p class="mt-1 text-xs text-slate-500">Raw snapshot history is stored for audit and device-observation updates. Tokens and passwords are never shown here.</p>

                                            @if ($recentPushSnapshots->isEmpty())
                                                <x-ui.empty-state label="Push monitoring" title="No push snapshots yet" message="Generate a token, manually install the RouterOS script, then wait for the first snapshot POST." />
                                            @else
                                                <div class="macho-table macho-table-stacked mt-2">
                                                    <table class="min-w-full text-xs">
                                                        <thead>
                                                        <tr class="border-b">
                                                            <th class="py-2 pr-3 text-left">Received</th>
                                                            <th class="py-2 pr-3 text-left">Status</th>
                                                            <th class="py-2 pr-3 text-left">Observed</th>
                                                            <th class="py-2 pr-3 text-left">Source IP</th>
                                                        </tr>
                                                        </thead>
                                                        <tbody>
                                                        @foreach ($recentPushSnapshots as $snapshot)
                                                            <tr class="border-b">
                                                                <td data-label="Received" class="py-2 pr-3">{{ $snapshot->received_at?->diffForHumans() ?? 'Unknown' }}</td>
                                                                <td data-label="Status" class="py-2 pr-3">{{ ucfirst($snapshot->status) }}</td>
                                                                <td data-label="Observed" class="py-2 pr-3">{{ $snapshot->observations_touched }}</td>
                                                                <td data-label="Source IP" class="py-2 pr-3">{{ $snapshot->source_ip ?: 'Unknown' }}</td>
                                                            </tr>
                                                        @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <div class="macho-card overflow-hidden mt-6">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">AP Chains</h3>
                            <p class="text-sm text-gray-500">
                                Arrange confirmed APs in upstream/downstream order so Fault Check can locate likely break points.
                            </p>
                        </div>

                        @if ($canRunOperationalActions)
                            <a href="{{ route('chains.create', ['site' => $site->id]) }}"
                               class="px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-semibold hover:bg-indigo-700">
                                Create Chain
                            </a>
                        @endif
                    </div>

                    @if ($site->chains->count() === 0)
                        <div class="text-center py-10 border border-dashed border-gray-300 rounded-lg bg-gray-50">
                            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-700">Chain Builder</p>
                            <h4 class="font-semibold text-gray-900">No chains yet</h4>
                            <p class="text-gray-500 mt-2">
                                Confirm APs from a scan result, create a chain, then run Fault Check to analyze the likely break point.
                            </p>

                            @if ($canRunOperationalActions)
                                <a href="{{ route('chains.create', ['site' => $site->id]) }}"
                                   class="inline-block mt-4 px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-semibold hover:bg-indigo-700">
                                    Create Chain
                                </a>
                            @endif
                        </div>
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Chain</th>
                                    <th class="text-left py-3">Source MikroTik</th>
                                    <th class="text-left py-3">APs</th>
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-right py-3">Actions</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($site->chains as $chain)
                                    <tr class="border-b">
                                        <td data-label="Chain" class="py-3 font-semibold">{{ $chain->name }}</td>

                                        <td data-label="Source MikroTik" class="py-3">{{ $chain->mikrotikDevice?->name ?? 'N/A' }}</td>

                                        <td data-label="APs" class="py-3">{{ $chain->nodes->count() }}</td>

                                        <td data-label="Status" class="py-3">
                                            <span class="px-2 py-1 bg-gray-100 text-gray-700 rounded text-xs">
                                                {{ ucfirst($chain->status) }}
                                            </span>
                                        </td>

                                        <td data-label="Actions" class="py-3 text-right">
                                            <div class="flex justify-end gap-3">
                                                <a href="{{ route('chains.show', $chain) }}"
                                                   class="text-indigo-600 hover:text-indigo-800 font-semibold">
                                                    View
                                                </a>

                                                @if ($canRunOperationalActions)
                                                    <a href="{{ route('chains.edit', $chain) }}"
                                                       class="text-gray-700 hover:text-gray-900 font-semibold">
                                                        Edit
                                                    </a>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            @if ($site->chains->count() > 0)
                <div class="bg-white shadow-sm sm:rounded-lg overflow-hidden mt-6 border border-gray-100">
                    <div class="p-6">
                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h3 class="text-lg font-bold text-gray-900">AP Chains Overview</h3>
                                <p class="text-sm text-gray-500">
                                    Compact network map previews for this site.
                                </p>
                            </div>

                            <a href="{{ route('chains.index', ['site' => $site->id]) }}"
                               class="text-sm text-indigo-600 hover:text-indigo-800 font-semibold">
                                View all chains
                            </a>
                        </div>

                        <div class="space-y-5">
                            @foreach ($site->chains as $chain)
                                <div class="border border-gray-200 rounded-lg p-4">
                                    <div class="flex items-center justify-between gap-4 mb-4">
                                        <div>
                                            <h4 class="font-bold text-gray-900">{{ $chain->name }}</h4>
                                            <p class="text-sm text-gray-500">
                                                Source: {{ $chain->mikrotikDevice?->name ?? 'N/A' }}
                                            </p>
                                        </div>

                                        <a href="{{ route('chains.show', $chain) }}"
                                           class="text-sm text-indigo-600 hover:text-indigo-800 font-semibold">
                                            Open map
                                        </a>
                                    </div>

                                    @include('chains.partials.map', [
                                        'chain' => $chain,
                                        'latestFaultDetection' => $chain->latestFaultDetection,
                                        'compact' => true,
                                    ])
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <div id="fault-location-intelligence" class="macho-card overflow-hidden mt-6">
                <div class="p-6">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Fault location intelligence</h3>
                            <p class="text-sm text-gray-500">
                                Open stored-data insights from historical device observations, push snapshots, and scheduled pull runs. These hints do not contact the router when you view the page.
                            </p>
                        </div>
                        <span class="macho-badge border-slate-200 bg-slate-50 text-slate-600">{{ $networkFaultEvents->count() }} open</span>
                    </div>

                    @if ($networkFaultEvents->isEmpty())
                        <x-ui.empty-state label="Fault intelligence" title="No open fault intelligence" message="Stored scans, push snapshots, and scheduled pull runs will create conservative check-first hints when patterns appear." />
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Severity</th>
                                    <th class="text-left py-3">Gateway</th>
                                    <th class="text-left py-3">Scope</th>
                                    <th class="text-left py-3">Interface</th>
                                    <th class="text-left py-3">Suspected Device</th>
                                    <th class="text-left py-3">Affected</th>
                                    <th class="text-left py-3">Summary</th>
                                    <th class="text-left py-3">Recommendation</th>
                                    <th class="text-left py-3">Last Detected</th>
                                    <th class="text-right py-3">Source</th>
                                </tr>
                                </thead>
                                <tbody>
                                @foreach ($networkFaultEvents as $event)
                                    <tr class="border-b align-top">
                                        <td data-label="Severity" class="py-3"><x-ui.severity-badge :severity="$event->severity" /></td>
                                        <td data-label="Gateway" class="py-3">{{ $event->mikrotikDevice?->name ?? 'N/A' }}</td>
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
                                        <td data-label="Last Detected" class="py-3 text-slate-600">{{ $event->last_detected_at?->diffForHumans() ?? 'Unknown' }}</td>
                                        <td data-label="Source" class="py-3 text-right">
                                            @if ($event->scanResult)
                                                <a href="{{ route('scan-results.show', $event->scanResult) }}" class="font-semibold text-indigo-600 hover:text-indigo-800">
                                                    Scan #{{ $event->scanResult->id }}
                                                </a>
                                            @else
                                                <span class="text-slate-500">{{ ucfirst(str_replace('_', ' ', $event->source_type ?? 'stored data')) }}</span>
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

            @php
                $faultAlertRuleEnabled = $faultNotificationRule?->enabled ?? true;
                $faultAlertMinSeverity = $faultNotificationRule?->min_severity ?? 'medium';
                $faultAlertCooldown = $faultNotificationRule?->cooldown_minutes ?? 30;
                $faultAlertNotifyResolved = $faultNotificationRule?->notify_resolved ?? true;
                $faultAlertChannels = $faultNotificationRule?->channels_json ?? ['in_app'];
                $faultAlertScopes = $faultNotificationRule?->scopes_json ?? ['gateway', 'uplink', 'lan_port', 'downstream_chain', 'ap_or_cpe'];
                $faultAlertChannelLabels = [
                    'in_app' => 'In-app',
                    'log' => 'Log',
                    'email_placeholder' => 'Email placeholder',
                    'sms_placeholder' => 'SMS placeholder',
                    'webhook_placeholder' => 'Webhook placeholder',
                ];
                $faultAlertScopeLabels = [
                    'gateway' => 'Gateway',
                    'uplink' => 'Uplink',
                    'lan_port' => 'LAN port',
                    'downstream_chain' => 'Downstream chain',
                    'ap_or_cpe' => 'AP/CPE',
                    'client_churn' => 'Client churn',
                    'unknown' => 'Unknown',
                ];
            @endphp

            <div id="fault-alerts" class="macho-card overflow-hidden mt-6">
                <div class="p-6">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Fault alerts</h3>
                            <p class="text-sm text-gray-500">
                                In-app alerts reuse the existing MACHO APP alert center. Email, SMS, and webhook channels are placeholders only and do not send externally yet.
                            </p>
                        </div>
                        <span class="macho-badge border-slate-200 bg-slate-50 text-slate-600">{{ $faultAlertDeliveries->count() }} recent</span>
                    </div>

                    <div class="grid gap-5 xl:grid-cols-[0.9fr_1.1fr]">
                        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4">
                            <div class="mb-3 flex items-center justify-between gap-3">
                                <div>
                                    <h4 class="font-bold text-slate-950">Notification rule</h4>
                                    <p class="text-xs text-slate-500">Site default for NetworkFaultEvent alerts.</p>
                                </div>
                                <x-ui.status-badge :status="$faultAlertRuleEnabled ? 'active' : 'disabled'" />
                            </div>

                            @if (! $alertsAllowed)
                                <p class="text-sm text-slate-600">Alerts are not included in your current plan. Upgrade to Growth ISP to receive fault alerts.</p>
                            @elseif ($canManageOperationalData)
                                @php
                                    $ruleFailed = $errors->any() && session()->hasOldInput('min_severity');
                                    $ruleChannels = $ruleFailed ? array_filter((array) old('channels', []), 'is_string') : $faultAlertChannels;
                                    $ruleScopes = $ruleFailed ? array_filter((array) old('scopes', []), 'is_string') : $faultAlertScopes;
                                @endphp
                                <form method="POST" action="{{ route('sites.fault-notification-rule.update', $site) }}" class="space-y-4">
                                    @csrf
                                    @method('PATCH')

                                    <label class="flex items-center gap-2 text-sm font-semibold text-slate-800">
                                        <input type="checkbox" name="enabled" value="1" class="rounded border-slate-300" @checked($ruleFailed ? (bool) old('enabled') : $faultAlertRuleEnabled)>
                                        Enable fault alerts
                                    </label>

                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <label class="block">
                                            <span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Minimum severity</span>
                                            <select name="min_severity" class="w-full rounded-md border-slate-300 text-sm">
                                                @foreach (['info' => 'Info', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'] as $value => $label)
                                                    <option value="{{ $value }}" @selected(($ruleFailed ? old('min_severity') : $faultAlertMinSeverity) === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>

                                        <label class="block">
                                            <span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Cooldown minutes</span>
                                            <input type="number" name="cooldown_minutes" min="0" max="1440" value="{{ $ruleFailed && is_scalar(old('cooldown_minutes')) ? old('cooldown_minutes') : ($ruleFailed ? '' : $faultAlertCooldown) }}" class="w-full rounded-md border-slate-300 text-sm">
                                        </label>
                                    </div>

                                    <label class="flex items-center gap-2 text-sm font-semibold text-slate-800">
                                        <input type="checkbox" name="notify_resolved" value="1" class="rounded border-slate-300" @checked($ruleFailed ? (bool) old('notify_resolved') : $faultAlertNotifyResolved)>
                                        Notify when fault appears resolved
                                    </label>

                                    <div>
                                        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Channels</p>
                                        <div class="grid gap-2 sm:grid-cols-2">
                                            @foreach ($faultAlertChannelLabels as $value => $label)
                                                <label class="flex items-center gap-2 text-sm text-slate-700">
                                                    <input type="checkbox" name="channels[]" value="{{ $value }}" class="rounded border-slate-300" @checked(in_array($value, $ruleChannels, true))>
                                                    {{ $label }}
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>

                                    <div>
                                        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Scopes</p>
                                        <div class="grid gap-2 sm:grid-cols-2">
                                            @foreach ($faultAlertScopeLabels as $value => $label)
                                                <label class="flex items-center gap-2 text-sm text-slate-700">
                                                    <input type="checkbox" name="scopes[]" value="{{ $value }}" class="rounded border-slate-300" @checked(in_array($value, $ruleScopes, true))>
                                                    {{ $label }}
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>

                                    <button type="submit" class="macho-primary-action">
                                        Save fault alert rule
                                    </button>
                                </form>
                            @else
                                <div class="space-y-2 text-sm text-slate-600">
                                    <p>Minimum severity: <span class="font-semibold">{{ ucfirst($faultAlertMinSeverity) }}</span></p>
                                    <p>Cooldown: <span class="font-semibold">{{ $faultAlertCooldown }} minutes</span></p>
                                    <p>Notify resolved: <span class="font-semibold">{{ $faultAlertNotifyResolved ? 'Yes' : 'No' }}</span></p>
                                    <p>Channels: <span class="font-semibold">{{ collect($faultAlertChannels)->map(fn ($channel) => $faultAlertChannelLabels[$channel] ?? $channel)->join(', ') }}</span></p>
                                </div>
                            @endif
                        </div>

                        <div>
                            <h4 class="font-bold text-slate-950">Alert history</h4>
                            <p class="mt-1 text-xs text-slate-500">Sent, suppressed, failed, and placeholder deliveries for this site.</p>

                            @if ($faultAlertDeliveries->isEmpty())
                                <x-ui.empty-state label="Fault alerts" title="No fault alert deliveries yet" message="Fault intelligence events that match the rule will appear here after evaluation." />
                            @else
                                <div class="macho-table macho-table-stacked mt-3">
                                    <table class="min-w-full text-xs">
                                        <thead>
                                        <tr class="border-b">
                                            <th class="py-2 pr-3 text-left">Status</th>
                                            <th class="py-2 pr-3 text-left">Severity</th>
                                            <th class="py-2 pr-3 text-left">Fault</th>
                                            <th class="py-2 pr-3 text-left">Channel</th>
                                            <th class="py-2 pr-3 text-left">Recipient</th>
                                            <th class="py-2 pr-3 text-left">Sent / Suppressed / Failed</th>
                                            <th class="py-2 pr-3 text-left">Reason</th>
                                            <th class="py-2 pr-3 text-right">Source</th>
                                        </tr>
                                        </thead>
                                        <tbody>
                                        @foreach ($faultAlertDeliveries as $delivery)
                                            <tr class="border-b align-top">
                                                <td data-label="Status" class="py-2 pr-3"><x-ui.status-badge :status="$delivery->status" /></td>
                                                <td data-label="Severity" class="py-2 pr-3"><x-ui.severity-badge :severity="$delivery->severity" /></td>
                                                <td data-label="Fault" class="py-2 pr-3 max-w-48">
                                                    <p class="font-semibold">{{ $delivery->title }}</p>
                                                    <p class="mt-1 text-slate-500">{{ ucfirst(str_replace('_', ' ', $delivery->delivery_type)) }}</p>
                                                </td>
                                                <td data-label="Channel" class="py-2 pr-3">{{ $faultAlertChannelLabels[$delivery->channel] ?? $delivery->channel }}</td>
                                                <td data-label="Recipient" class="py-2 pr-3">{{ $delivery->recipient ?: 'N/A' }}</td>
                                                <td data-label="Sent / Suppressed / Failed" class="py-2 pr-3 text-slate-600">
                                                    {{ $delivery->sent_at?->diffForHumans() ?? $delivery->failed_at?->diffForHumans() ?? $delivery->created_at?->diffForHumans() ?? 'Unknown' }}
                                                </td>
                                                <td data-label="Reason" class="py-2 pr-3">{{ $delivery->suppression_reason ?: $delivery->error_message ?: 'N/A' }}</td>
                                                <td data-label="Source" class="py-2 pr-3 text-right">
                                                    @if ($delivery->networkFaultEvent?->scanResult)
                                                        <a href="{{ route('scan-results.show', $delivery->networkFaultEvent->scanResult) }}" class="font-semibold text-indigo-600 hover:text-indigo-800">
                                                            Scan #{{ $delivery->networkFaultEvent->scanResult->id }}
                                                        </a>
                                                    @elseif ($delivery->networkFaultEvent)
                                                        <a href="#fault-location-intelligence" class="font-semibold text-indigo-600 hover:text-indigo-800">
                                                            Fault #{{ $delivery->networkFaultEvent->id }}
                                                        </a>
                                                    @else
                                                        N/A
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
                </div>
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg overflow-hidden mt-6 border border-gray-100">
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900">Recent Scans</h3>
                            <p class="text-sm text-gray-500">
                                Latest scan results for this site.
                            </p>
                        </div>

                        <a href="{{ route('scans.index') }}"
                           class="text-sm text-indigo-600 hover:text-indigo-800 font-semibold">
                            View all scans
                        </a>
                    </div>

                    @if ($recentScans->count() === 0)
                        <div class="text-center py-10 border border-dashed border-gray-300 rounded-lg">
                            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-700">Scan history</p>
                            <h4 class="font-semibold text-gray-900">No scans have been run for this site yet</h4>
                            <p class="text-gray-500 mt-2">
                                Add and test a MikroTik gateway, then run Scan for APs to discover likely access points and connected devices.
                            </p>

                            @if ($canRunOperationalActions && $singleMikrotik)
                                <form method="POST" action="{{ route('mikrotik-devices.free-scan', [$site, $singleMikrotik]) }}" class="mt-4">
                                    @csrf

                                    <button type="submit"
                                            class="px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-semibold hover:bg-indigo-700">
                                        Scan for APs
                                    </button>
                                </form>
                            @elseif ($canRunOperationalActions && $site->mikrotikDevices->count() > 1)
                                <a href="#mikrotik-gateways"
                                   class="inline-block mt-4 px-4 py-2 bg-white border border-gray-300 text-gray-700 rounded-md text-sm font-semibold hover:bg-gray-50">
                                    Choose gateway row
                                </a>
                            @elseif ($canManageOperationalData)
                                <a href="{{ route('mikrotik-devices.create', $site) }}"
                                   class="inline-block mt-4 px-4 py-2 bg-indigo-600 text-white rounded-md text-sm font-semibold hover:bg-indigo-700">
                                    Add MikroTik
                                </a>
                            @endif
                        </div>
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Scan</th>
                                    <th class="text-left py-3">MikroTik</th>
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-left py-3">Devices</th>
                                    <th class="text-left py-3">Faults</th>
                                    <th class="text-left py-3">Started</th>
                                    <th class="text-right py-3">Action</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($recentScans as $scan)
                                    <tr class="border-b">
                                        <td data-label="Scan" class="py-3 font-semibold">#{{ $scan->id }}</td>
                                        <td data-label="MikroTik" class="py-3">{{ $scan->mikrotikDevice?->name ?? 'N/A' }}</td>
                                        <td data-label="Status" class="py-3">{{ ucfirst($scan->scan_status) }}</td>
                                        <td data-label="Devices" class="py-3">{{ $scan->detected_devices_count }}</td>
                                        <td data-label="Faults" class="py-3">{{ $scan->fault_detections_count }}</td>
                                        <td data-label="Started" class="py-3">{{ $scan->started_at?->diffForHumans() ?? 'N/A' }}</td>
                                        <td data-label="Action" class="py-3 text-right">
                                            <a href="{{ route('scan-results.show', $scan) }}"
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

        </div>
    </div>
</x-app-layout>
