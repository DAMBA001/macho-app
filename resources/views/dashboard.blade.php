<x-app-layout>
    @php
        $rolePermissions = app(\App\Services\RolePermissionService::class);
        $canManageOperationalData = $rolePermissions->canManageOperationalData(auth()->user());
        $canRunOperationalActions = $rolePermissions->canRunOperationalActions(auth()->user());
        $canManageBilling = $rolePermissions->canManageBilling(auth()->user());
        $canOpenStepUrl = function (?string $url) use ($canManageOperationalData, $canRunOperationalActions): bool {
            if (! $url) {
                return false;
            }

            $path = (string) parse_url($url, PHP_URL_PATH);

            if (str_ends_with($path, '/sites/create') || preg_match('#/sites/\d+/mikrotik-devices/create$#', $path)) {
                return $canManageOperationalData;
            }

            if (str_ends_with($path, '/chains/create')) {
                return $canRunOperationalActions;
            }

            return true;
        };
        $nextActionUrl = $setupProgress['next_action']['url'] ?? route('sites.index');
        if (! $canOpenStepUrl($nextActionUrl)) {
            $nextActionUrl = route('sites.index');
        }
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <p class="macho-section-title">Network operations center</p>
                <div class="mt-2 flex flex-wrap items-center gap-3">
                    <h2 class="macho-page-title">{{ auth()->user()->account?->company_name ?? 'MACHO APP Dashboard' }}</h2>
                    <x-ui.role-badge :role="auth()->user()->role ?? 'viewer'" />
                </div>
                <p class="mt-3 max-w-2xl text-sm">Live intelligence for MikroTik gateways, AP paths, monitoring, fault detection, and alerts.</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <a href="{{ route('sites.index') }}" class="macho-dark-action">Open sites</a>
                @if ($canManageOperationalData)<a href="{{ route('sites.create') }}" class="macho-primary-action">Add site</a>@endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto space-y-6">
            @if (session('success'))<x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>@endif
            @if (session('error'))<x-ui.alert-banner tone="danger">{{ session('error') }}</x-ui.alert-banner>@endif
            @if (($planSummary['subscription_status'] ?? null) === 'trial' && ($planSummary['expires_at'] ?? null))
                <x-ui.alert-banner tone="warning">Your trial ends {{ $planSummary['expires_at']->diffForHumans() }}.@if ($canManageBilling) <a href="{{ route('billing.index') }}" class="font-bold underline">Review plans</a>@endif</x-ui.alert-banner>
            @endif

            @includeIf('onboarding.partials.dashboard')

            @includeIf('reporting.partials.dashboard')

            <section class="macho-card-dark macho-grid-depth macho-purple-wash macho-tilt">
                <div class="relative p-6 sm:p-8">
                    <div class="grid gap-7 lg:grid-cols-[1.4fr_.8fr] lg:items-center">
                        <div>
                            <p class="text-[11px] font-black uppercase tracking-[.2em] text-cyan-300">Command center / live account posture</p>
                            <h3 class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">{{ $setupProgress['next_action']['label'] ?? 'Your network is ready for its next move.' }}</h3>
                            <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-300">MACHO APP keeps discovery, gateway health, AP chains, and faults in one operational view—without writing to your network.</p>
                            <div class="mt-6 flex flex-wrap gap-3">
                                @if ($canManageOperationalData || $canRunOperationalActions)<a href="{{ $nextActionUrl }}" class="macho-primary-action">{{ $nextActionUrl === ($setupProgress['next_action']['url'] ?? null) ? ($setupProgress['next_action']['action'] ?? 'Open sites') : 'Open sites' }}</a>@endif
                                @if (($setupProgress['is_complete'] ?? false) === false && $canManageOperationalData)<a href="{{ route('setup.index') }}" class="macho-dark-action">Open guided setup</a>@endif
                                <a href="{{ route('alerts.index') }}" class="macho-dark-action">{{ $unreadAlertCount }} unread alerts</a>
                            </div>
                        </div>
                        <div class="rounded-2xl border border-white/10 bg-white/5 p-5 backdrop-blur">
                            <p class="text-xs font-bold uppercase tracking-[.16em] text-slate-400">Setup signal</p>
                            <div class="mt-3 flex items-center justify-between gap-4"><x-ui.progress-ring :value="$setupProgress['percentage'] ?? 0" class="bg-white/10" /><p class="max-w-[10rem] text-right text-sm text-cyan-200">Setup Progress: {{ $setupProgress['completed'] ?? 0 }}/{{ $setupProgress['total'] ?? 0 }} complete</p></div>
                            <x-ui.progress-bar class="mt-5" :value="$setupProgress['percentage'] ?? 0" />
                            <p class="mt-4 text-xs leading-5 text-slate-300">Signed in with {{ ucfirst(auth()->user()->role ?? 'viewer') }} access. Operational actions remain role-aware; alerts are in-app only while external notifications are planned.</p>
                        </div>
                    </div>
                </div>
            </section>

            <section>
                <div class="mb-3 flex items-center justify-between"><h3 class="macho-section-title">Network at a glance</h3><span class="text-xs font-bold text-slate-500">Live account totals</span></div>
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-ui.stat-card label="Sites" :value="$sitesCount" icon="sites" :href="route('sites.index')" hint="Open site operations" />
                    <x-ui.stat-card label="MikroTiks" :value="$mikrotiksCount" icon="router" :href="route('sites.index')" hint="Gateway inventory" />
                    <x-ui.stat-card label="Confirmed APs" :value="$accessPointsCount" icon="wifi" :href="route('access-points.index')" hint="Open AP inventory" />
                    <x-ui.stat-card label="Chains" :value="$chainsCount" icon="network" :href="route('chains.index')" hint="View network paths" />
                    <x-ui.stat-card label="Open Faults" :value="$openFaultsCount" icon="fault" :href="route('faults.index')" hint="Review fault queue" />
                    <x-ui.stat-card label="Recent Scans" :value="$recentScansCount" icon="scan" :href="route('scans.index')" hint="Last 7 days" />
                    <x-ui.stat-card label="Latest Scan" :value="$latestScan?->created_at?->diffForHumans() ?? 'Never'" icon="health" :href="route('scans.index')" hint="View Scan History" />
                    <x-ui.stat-card label="Plan" :value="$planSummary['plan_name'] ?? 'No Plan'" icon="billing" :href="$canManageBilling ? route('billing.index') : null" hint="Plan usage and limits" />
                </div>
            </section>

            <section class="macho-card overflow-hidden">
                <div class="grid gap-6 p-6 lg:grid-cols-[.75fr_1.25fr] lg:p-8">
                    <div class="flex flex-col justify-between rounded-2xl bg-slate-950 p-6 text-white">
                        <div><p class="text-[11px] font-black uppercase tracking-[.2em] text-cyan-300">Network Intelligence</p><h3 class="mt-2 text-2xl font-black">Account health score</h3><p class="mt-2 text-sm leading-6 text-slate-300">A live posture signal from open faults and monitoring coverage.</p></div>
                        <div class="mt-6 flex items-center gap-5"><x-ui.progress-ring :value="$dashboardInsights['health_score']" class="bg-white/10" /><div><x-ui.signal :status="$dashboardInsights['health_score'] >= 75 ? 'healthy' : 'warning'" label="Health signal" /><p class="mt-2 text-sm text-slate-300">{{ $dashboardInsights['monitoring_coverage'] }}% gateway monitoring coverage</p></div></div>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2 macho-purple-wash">
                        <div class="macho-panel macho-purple-edge"><div class="flex items-center justify-between"><p class="macho-kpi-label">Scan activity</p><x-ui.icon name="scan" class="h-5 w-5 text-violet-600" /></div><x-ui.sparkline class="mt-4" :values="$dashboardInsights['scan_trend']" color="#8b5cf6" /><p class="text-xs font-bold text-slate-500">Last 7 days</p></div>
                        <div class="macho-panel"><div class="flex items-center justify-between"><p class="macho-kpi-label">Fault trend</p><x-ui.icon name="fault" class="h-5 w-5 text-red-500" /></div><x-ui.sparkline class="mt-4" :values="$dashboardInsights['fault_trend']" color="#ef4444" /><p class="text-xs font-bold text-slate-500">Last 7 days</p></div>
                        <div class="macho-panel"><p class="macho-kpi-label">AP confirmation</p><div class="mt-3 flex items-center gap-4"><x-ui.progress-ring :value="$dashboardInsights['ap_confirmation_rate']" size="h-16 w-16" /><p class="text-sm text-slate-500">Confirmed inventory coverage</p></div></div>
                        <div class="macho-panel"><p class="macho-kpi-label">Alert severity mix</p><div class="mt-4 flex h-3 overflow-hidden rounded-full bg-slate-100"><span class="bg-red-500" style="width: {{ array_sum($dashboardInsights['alert_severity']) ? ($dashboardInsights['alert_severity']['critical'] / array_sum($dashboardInsights['alert_severity']) * 100) : 0 }}%"></span><span class="bg-amber-400" style="width: {{ array_sum($dashboardInsights['alert_severity']) ? ($dashboardInsights['alert_severity']['warning'] / array_sum($dashboardInsights['alert_severity']) * 100) : 0 }}%"></span><span class="bg-cyan-400 flex-1"></span></div><p class="mt-3 text-xs text-slate-500">Critical {{ $dashboardInsights['alert_severity']['critical'] }} · Warning {{ $dashboardInsights['alert_severity']['warning'] }}</p></div>
                    </div>
                </div>
            </section>

            @if ($setupProgress && ! $setupProgress['is_complete'])
                <x-ui.card title="Getting Started" subtitle="Finish these milestones to move from account setup to full network visibility.">
                    <div class="grid gap-3 md:grid-cols-2">
                        @foreach ($setupProgress['steps'] as $step)
                            @php($stepOpenable = $canOpenStepUrl($step['url'] ?? null))
                            @if ($stepOpenable)
                                <a href="{{ $step['url'] }}" class="group flex items-center justify-between gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 transition hover:border-cyan-300 hover:bg-cyan-50">
                                    <div><p class="font-bold text-slate-950">{{ $step['label'] }}</p><p class="mt-1 text-xs text-slate-500">{{ $step['action'] }}</p></div>
                                    <x-ui.status-badge :status="$step['completed'] ? 'completed' : 'pending'" />
                                </a>
                            @else
                                <div class="flex items-center justify-between gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                                    <div><p class="font-bold text-slate-950">{{ $step['label'] }}</p><p class="mt-1 text-xs text-slate-500">{{ $step['action'] }}</p></div>
                                    <x-ui.status-badge :status="$step['completed'] ? 'completed' : 'pending'" />
                                </div>
                            @endif
                        @endforeach
                    </div>
                </x-ui.card>
            @elseif ($setupProgress)
                <x-ui.card title="Network is set up" subtitle="Keep operational visibility current with the next safe actions.">
                    <div class="flex flex-wrap gap-3"><a href="{{ route('scans.index') }}" class="macho-primary-action">Run / review scans</a><a href="{{ route('faults.index') }}" class="macho-secondary-action">Check faults</a><a href="{{ route('reports.index') }}" class="macho-secondary-action">View reports</a>@if ($canManageOperationalData)<a href="{{ route('scanner-readiness.index') }}" class="macho-secondary-action">Scanner readiness</a>@endif</div>
                </x-ui.card>
            @endif

            <div class="grid gap-6 xl:grid-cols-3">
                <x-ui.card class="xl:col-span-2" title="Network health" subtitle="Continuous monitoring and fault posture across your active infrastructure.">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="macho-panel"><x-ui.signal status="{{ $monitoringEnabledCount > 0 ? 'online' : 'pending' }}" label="Monitoring enabled" /><p class="macho-kpi-value">{{ $monitoringEnabledCount }}</p><p class="mt-2 text-xs text-slate-500">Gateways on schedule</p></div>
                        <div class="macho-panel"><p class="macho-kpi-label">Due scans</p><p class="macho-kpi-value">{{ $dueMonitoringScansCount }}</p><p class="mt-2 text-xs text-slate-500">Awaiting monitoring cycle</p></div>
                        <div class="macho-panel"><p class="macho-kpi-label">Healthy chains</p><p class="macho-kpi-value text-emerald-700">{{ $healthyChainsCount }}</p><p class="mt-2 text-xs text-slate-500">{{ $chainsWithActiveFaultsCount }} with active faults</p></div>
                    </div>
                    <div class="mt-5 flex flex-wrap gap-3"><a href="{{ route('sites.index') }}" class="macho-secondary-action">Manage gateways</a><a href="{{ route('chains.index') }}" class="macho-secondary-action">View Chains</a><a href="{{ route('faults.index') }}" class="macho-secondary-action">View faults</a><a href="{{ route('reports.index') }}" class="macho-secondary-action">Open Reports</a></div>
                </x-ui.card>
                <x-ui.card title="Plan usage" subtitle="Current account capacity, subscription status, and upgrade signal.">
                    <div class="mb-5 rounded-xl border border-slate-200 bg-slate-50/80 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p class="text-xs font-black uppercase tracking-[.16em] text-slate-500">Active plan</p>
                                <p class="mt-1 text-lg font-black text-slate-950">{{ $planSummary['plan_name'] ?? 'No Plan' }}</p>
                            </div>
                            <span class="macho-badge bg-cyan-100 text-cyan-800">Subscription: {{ ucfirst($planSummary['subscription_status'] ?? 'none') }}</span>
                        </div>
                        <p class="mt-3 text-xs leading-5 text-slate-500">{{ $planSummary['upgrade_recommendation'] ?? 'Open billing to review plan capacity before adding more network assets.' }}</p>
                    </div>
                    @foreach (['sites' => 'Sites', 'mikrotiks' => 'MikroTiks', 'aps' => 'Confirmed APs'] as $key => $label)
                        <div class="{{ $loop->first ? '' : 'mt-5' }}"><div class="flex justify-between gap-4 text-sm"><span class="font-bold text-slate-800">{{ $label }}</span><span class="text-slate-500">{{ $planSummary[$key]['used'] ?? 0 }} / {{ $planSummary[$key]['max'] ?? 0 }}</span></div><x-ui.progress-bar class="mt-2" :value="$planSummary[$key]['percentage'] ?? 0" />@if ($planSummary[$key]['warning'] ?? null)<p class="mt-2 text-xs font-bold text-amber-700">{{ $planSummary[$key]['warning'] }}</p>@endif</div>
                    @endforeach
                    @if ($canManageBilling)<a href="{{ route('billing.index') }}" class="macho-primary-action mt-6 w-full">Open billing</a>@endif
                </x-ui.card>
            </div>

            <div class="grid gap-6 xl:grid-cols-2">
                <x-ui.table-shell title="Priority alerts" subtitle="Warning and critical conditions needing operator attention.">
                    @if ($recentHighAlerts->isEmpty())<x-ui.empty-state label="Priority alerts" title="All clear" message="No recent warning or critical alerts are waiting for review." />
                    @else
                        <div class="macho-table macho-table-stacked"><table><thead><tr><th>Severity</th><th>Alert</th><th>Site</th><th>Raised</th></tr></thead><tbody>@foreach ($recentHighAlerts as $alert)<tr><td data-label="Severity" class="whitespace-nowrap"><x-ui.severity-badge :severity="$alert->severity" /></td><td data-label="Alert" class="font-bold">{{ $alert->title }}</td><td data-label="Site">{{ $alert->site?->name ?? 'N/A' }}</td><td data-label="Raised">{{ $alert->created_at->diffForHumans() }}</td></tr>@endforeach</tbody></table></div>
                    @endif
                    <div class="mt-4 flex flex-wrap gap-3"><a href="{{ route('alerts.index') }}" class="macho-secondary-action">Open alerts</a><a href="{{ route('notification-settings.index') }}" class="macho-secondary-action">Notification readiness</a></div>
                </x-ui.table-shell>
                <x-ui.table-shell title="Recent Activity" subtitle="A concise operator timeline across the account.">
                    @if ($recentEvents->isEmpty())<x-ui.empty-state label="Recent activity" title="No activity yet" message="Tests, scans, confirmations, and fault checks will appear here." />
                    @else
                        <div class="space-y-3">@foreach ($recentEvents as $event)<div class="flex gap-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3"><x-ui.severity-badge :severity="$event->severity" /><div class="min-w-0"><p class="font-bold text-slate-900">{{ $event->title }}</p><p class="mt-1 truncate text-xs text-slate-500">{{ $event->message }}</p></div><p class="ms-auto shrink-0 text-xs text-slate-500">{{ $event->created_at->diffForHumans() }}</p></div>@endforeach</div>
                    @endif
                    <a href="{{ route('activity.index') }}" class="macho-secondary-action mt-4">View activity</a>
                </x-ui.table-shell>
            </div>
        </div>
    </div>
</x-app-layout>
