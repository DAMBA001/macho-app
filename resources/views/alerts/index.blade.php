<x-app-layout>
    @php
        $canRunOperationalActions = app(\App\Services\RolePermissionService::class)
            ->canRunOperationalActions(auth()->user());
        $criticalUnread = $alertStats['critical_unread'];
        $warningUnread = $alertStats['warning_unread'];
        $eventTypeLabels = [
            'chain_break' => 'Fault detected / likely chain break',
            'mikrotik_test_failed' => 'Gateway connection test failed',
            'mikrotik_scan_failed' => 'Scan failed',
            'free_scan_blocked' => 'Free scan blocked',
            'monitoring_scan_failed' => 'Monitoring scan failed',
            'plan_limit_blocked' => 'Plan limit reached',
            'ap_scan_completed' => 'Scan completed',
            'network_fault_event' => 'Fault intelligence alert',
            'network_fault_resolved' => 'Fault appears resolved',
        ];
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Signal center</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Alerts
                </h2>
                <p class="mt-2 text-sm">
                    In-app alerts are active for info, warning, critical, read, and acknowledged states. External Email, WhatsApp, SMS, and push notifications are planned but not connected yet.
                </p>
            </div>

            <div class="flex flex-wrap gap-3">
                <a href="{{ route('notification-settings.index') }}" class="macho-dark-action">Notification settings</a>
                @if ($unreadCount > 0 && $canRunOperationalActions)
                    <form method="POST" action="{{ route('alerts.read-all') }}">
                        @csrf

                        <button type="submit"
                                class="macho-primary-action">
                            Mark all read
                        </button>
                    </form>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if (session('success'))
                <div class="macho-flash-success">
                    {{ session('success') }}
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Unread Alerts</p>
                    <p class="text-3xl font-bold text-gray-900">{{ $unreadCount }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Critical</p>
                    <p class="text-3xl font-bold text-red-700">{{ $alertStats['critical'] }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Warnings</p>
                    <p class="text-3xl font-bold text-yellow-700">{{ $alertStats['warning'] }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Info / resolved</p>
                    <p class="text-3xl font-bold text-cyan-700">{{ $alertStats['handled'] }}</p>
                </div>
            </div>

            <div class="grid gap-4 mb-6 lg:grid-cols-[1.15fr_.85fr]">
                <div class="macho-card-dark">
                    <div class="p-6">
                        <p class="macho-section-title text-cyan-300">Escalation model</p>
                        <h3 class="mt-2 text-2xl font-black text-white">Prioritize critical and unread warning signals first</h3>
                        <div class="mt-5 grid gap-3 md:grid-cols-3">
                            <div class="rounded-xl border border-red-300/20 bg-red-400/10 p-4">
                                <p class="text-sm font-black text-red-100">Critical</p>
                                <p class="mt-1 text-xs leading-5 text-slate-300">Gateway offline, likely chain break, or repeated monitoring failure.</p>
                            </div>
                            <div class="rounded-xl border border-amber-300/20 bg-amber-400/10 p-4">
                                <p class="text-sm font-black text-amber-100">Warning</p>
                                <p class="mt-1 text-xs leading-5 text-slate-300">Scan failed, free scan blocked, AP missing, or plan limit reached.</p>
                            </div>
                            <div class="rounded-xl border border-cyan-300/20 bg-cyan-400/10 p-4">
                                <p class="text-sm font-black text-cyan-100">Info / read</p>
                                <p class="mt-1 text-xs leading-5 text-slate-300">Routine events and alerts already handled in-app.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="macho-card">
                    <div class="p-6">
                        <p class="macho-section-title">Notification readiness</p>
                        <h3 class="mt-2 text-xl font-black text-slate-950">In-app alerts only today</h3>
                        <p class="mt-3 text-sm leading-6 text-slate-500">No external Email, WhatsApp, SMS, or push provider is connected yet. Future notifications should use these same in-app alert records as the source of truth.</p>
                        <a href="{{ route('notification-settings.index') }}" class="macho-secondary-action mt-5">View placeholders</a>
                    </div>
                </div>
            </div>

            @if ($criticalUnread->isNotEmpty() || $warningUnread->isNotEmpty())
                <div class="grid gap-4 mb-6 lg:grid-cols-2">
                    @if ($criticalUnread->isNotEmpty())
                        <div class="rounded-2xl border border-red-200 bg-red-50 p-5">
                            <p class="text-xs font-black uppercase tracking-[.16em] text-red-700">Unread critical alerts</p>
                            <div class="mt-3 space-y-3">
                                @foreach ($criticalUnread->take(3) as $alert)
                                    <div class="rounded-xl bg-white/80 p-3">
                                        <p class="font-black text-red-950">{{ $alert->title }}</p>
                                        <p class="mt-1 text-xs text-red-700">{{ $alert->site?->name ?? 'No site' }} · {{ $alert->created_at->diffForHumans() }}</p>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($warningUnread->isNotEmpty())
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                            <p class="text-xs font-black uppercase tracking-[.16em] text-amber-700">Unread warnings</p>
                            <div class="mt-3 space-y-3">
                                @foreach ($warningUnread->take(3) as $alert)
                                    <div class="rounded-xl bg-white/80 p-3">
                                        <p class="font-black text-amber-950">{{ $alert->title }}</p>
                                        <p class="mt-1 text-xs text-amber-700">{{ $alert->site?->name ?? 'No site' }} · {{ $alert->created_at->diffForHumans() }}</p>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif

            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    @if ($alerts->count() === 0)
                        <x-ui.empty-state label="Alerts"
                            title="No alerts yet"
                            message="Important fault detected, scan failed, gateway offline, free scan blocked, monitoring scan failed, and plan limit reached alerts will appear here in-app." />
                    @else
                        <div class="macho-table macho-table-stacked overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50">
                                <tr class="border-b">
                                    <th class="text-left py-3">Status</th>
                                    <th class="text-left py-3">Severity</th>
                                    <th class="text-left py-3">Escalation type</th>
                                    <th class="text-left py-3">Title</th>
                                    <th class="text-left py-3">Message</th>
                                    <th class="text-left py-3">Site</th>
                                    <th class="text-left py-3">MikroTik</th>
                                    <th class="text-left py-3">Related</th>
                                    <th class="text-left py-3">Created</th>
                                    <th class="text-right py-3">Action</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($alerts as $alert)
                                    <tr class="border-b {{ ! $alert->read_at && $alert->severity === 'critical' ? 'bg-red-50/70' : (! $alert->read_at ? 'bg-cyan-50/40' : '') }}">
                                        <td data-label="Status" class="py-3">
                                            @if ($alert->read_at)
                                                <x-ui.status-badge status="read" />
                                            @else
                                                <span class="macho-badge bg-cyan-100 text-cyan-800">Unread</span>
                                            @endif
                                        </td>

                                        <td data-label="Severity" class="py-3">
                                            @if ($alert->severity === 'critical')
                                                <x-ui.severity-badge severity="critical" />
                                            @elseif ($alert->severity === 'warning')
                                                <x-ui.severity-badge severity="warning" />
                                            @else
                                                <x-ui.severity-badge :severity="$alert->severity" />
                                            @endif
                                        </td>

                                        <td data-label="Escalation type" class="py-3 text-slate-600">{{ $eventTypeLabels[$alert->event_type] ?? ucfirst(str_replace('_', ' ', $alert->event_type)) }}</td>
                                        <td data-label="Title" class="py-3 font-semibold">{{ $alert->title }}</td>
                                        <td data-label="Message" class="py-3">{{ $alert->message }}</td>
                                        <td data-label="Site" class="py-3">{{ $alert->site?->name ?? 'N/A' }}</td>
                                        <td data-label="MikroTik" class="py-3">{{ $alert->mikrotikDevice?->name ?? 'N/A' }}</td>
                                        <td data-label="Related" class="py-3">{{ $alert->related_type ? $alert->related_type . ' #' . $alert->related_id : 'N/A' }}</td>
                                        <td data-label="Created" class="py-3">{{ $alert->created_at->diffForHumans() }}</td>
                                        <td data-label="Action" class="py-3 text-right">
                                            <div class="macho-table-actions">
                                                @if ($alert->related_type === 'NetworkFaultEvent' && $alert->site)
                                                    <a href="{{ route('sites.show', $alert->site) }}#fault-alerts"
                                                       class="macho-inline-link">
                                                        View alert rule
                                                    </a>
                                                @elseif ($alert->related_type === 'FaultDetection' && $alert->related_id)
                                                    <a href="{{ route('faults.index') }}"
                                                       class="macho-inline-link">
                                                        View faults
                                                    </a>
                                                @elseif ($alert->related_type === 'ScanResult' && $alert->related_id)
                                                    <a href="{{ route('scan-results.show', $alert->related_id) }}"
                                                       class="macho-inline-link">
                                                        View scan
                                                    </a>
                                                @elseif ($alert->site)
                                                    <a href="{{ route('sites.show', $alert->site) }}"
                                                       class="macho-inline-link">
                                                        View site
                                                    </a>
                                                @endif

                                                @if (! $alert->read_at && $canRunOperationalActions)
                                                    <form method="POST" action="{{ route('alerts.read', $alert) }}">
                                                        @csrf

                                                        <button type="submit"
                                                                class="macho-inline-link">
                                                            Mark read
                                                        </button>
                                                    </form>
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

            <x-ui.pagination :items="$alerts" />
        </div>
    </div>
</x-app-layout>
