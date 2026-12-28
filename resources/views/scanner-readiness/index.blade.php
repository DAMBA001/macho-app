<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Hardware readiness</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                Scanner Readiness
            </h2>
            <p class="mt-2 text-sm">
                Prepare for safe real MikroTik hardware testing without running a scan from this page.
            </p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="macho-alert macho-alert-warning macho-purple-edge flex gap-4">
                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-amber-200 text-amber-900"><x-ui.icon name="shield" class="h-6 w-6" /></span>
                <div>
                <h3 class="font-black text-amber-950">Read-only safety notice</h3>
                <p class="mt-2 text-sm text-amber-900">
                    Use read-only MikroTik credentials. MACHO APP only runs read-only scanner commands and does not change Hotspot, PPPoE, RADIUS, queues, firewall, NAT, IP pools, bridge ports, scripts, schedulers, or billing systems.
                </p>
                </div>
            </div>

            <div class="macho-card p-6">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <p class="macho-section-title">Field trial checklist</p>
                        <h3 class="mt-1 text-lg font-black text-slate-950">Start with one gateway and verify every result in the field</h3>
                    </div>
                    <x-ui.status-badge :status="$checks['scanner_mode'] === 'real' ? 'warning' : 'pending'">
                        {{ $checks['scanner_mode'] === 'real' ? 'Real mode: verify results' : 'Mock mode: no hardware contact' }}
                    </x-ui.status-badge>
                </div>
                <ol class="mt-5 grid gap-3 text-sm text-slate-700 md:grid-cols-2">
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">1. Scope</span><br>Choose one low-risk gateway and a maintenance window; do not begin with the whole network.</li>
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">2. Credentials</span><br>Use a dedicated read-only SSH user. Never enter an administrator or shared billing account.</li>
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">3. Connectivity</span><br>Run Test Connection first. Confirm host, port, VPN/routing, and firewall reachability from this app server.</li>
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">4. Scan validation</span><br>Compare router identity, interface counts, and AP candidates with the physical installation before confirming anything.</li>
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">5. Physical order</span><br>Record APs from the gateway outward; do not infer cable or wireless hop order from a MAC address or confidence score.</li>
                    @if ($showDeploymentDetails)
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">6. Roll back safely</span><br>Keep mock mode for demos. After the trial, return to <span class="font-mono">MIKROTIK_SCANNER_MODE=mock</span> if real scanning is not continuing.</li>
                    @else
                    <li class="macho-panel-muted"><span class="font-black text-cyan-700">6. Roll back safely</span><br>If scanning is not continuing, disable monitoring for the gateway and remove its read-only user on the router.</li>
                    @endif
                </ol>
            </div>

            @if ($showDeploymentDetails)
            <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Scanner mode</p>
                    <p class="mt-2 text-2xl font-bold text-gray-900">{{ $checks['scanner_mode'] }}</p>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Python binary</p>
                    <p class="mt-2 font-semibold text-gray-900 break-all">{{ $checks['python_binary'] }}</p>
                    <x-ui.status-badge class="mt-3" :status="$checks['python']['ok'] ? 'success' : 'warning'">
                        {{ $checks['python']['ok'] ? 'Python works' : 'Check Python' }}
                    </x-ui.status-badge>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Scanner script</p>
                    <p class="mt-2 font-semibold text-gray-900">{{ $checks['script_exists'] ? 'Found' : 'Missing' }}</p>
                    <x-ui.status-badge class="mt-3" :status="$checks['script_exists'] ? 'success' : 'warning'">
                        scanner/mikrotik_scanner.py
                    </x-ui.status-badge>
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">MikroTik gateways</p>
                    <p class="mt-2 text-2xl font-bold text-gray-900">{{ $gatewayCount }}</p>
                    <p class="mt-2 text-xs text-gray-500">Add a gateway before real testing.</p>
                </div>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="macho-card p-6">
                    <h3 class="font-black text-slate-950">Environment Checks</h3>
                    <dl class="mt-4 space-y-4">
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-sm text-gray-600">Python executable</dt>
                            <dd class="text-sm text-right">
                                <x-ui.status-badge :status="$checks['python']['ok'] ? 'success' : 'warning'">
                                    {{ $checks['python']['ok'] ? 'PASS' : 'WARN' }}
                                </x-ui.status-badge>
                                <p class="mt-1 text-gray-500">{{ $checks['python']['message'] }}</p>
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-sm text-gray-600">Paramiko import</dt>
                            <dd class="text-sm text-right">
                                <x-ui.status-badge :status="$checks['paramiko']['ok'] ? 'success' : 'warning'">
                                    {{ $checks['paramiko']['ok'] ? 'PASS' : 'WARN' }}
                                </x-ui.status-badge>
                                <p class="mt-1 text-gray-500">{{ $checks['paramiko']['message'] }}</p>
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-sm text-gray-600">Allowed command list</dt>
                            <dd class="text-sm text-right">
                                <x-ui.status-badge :status="$checks['command_list_matches_allowed'] ? 'success' : 'warning'">
                                    {{ $checks['command_list_matches_allowed'] ? 'PASS' : 'WARN' }}
                                </x-ui.status-badge>
                                <p class="mt-1 text-gray-500">Must match the approved read-only set exactly.</p>
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-sm text-gray-600">Forbidden command guard</dt>
                            <dd class="text-sm text-right">
                                <x-ui.status-badge :status="count($checks['forbidden_findings']) === 0 ? 'success' : 'failed'">
                                    {{ count($checks['forbidden_findings']) === 0 ? 'PASS' : 'FAIL' }}
                                </x-ui.status-badge>
                                <p class="mt-1 text-gray-500">
                                    {{ count($checks['forbidden_findings']) === 0 ? 'No forbidden scanner commands found.' : implode(', ', $checks['forbidden_findings']) }}
                                </p>
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="macho-card p-6">
                    <h3 class="font-black text-slate-950">Real Hardware Testing Checklist</h3>
                    <ol class="mt-4 space-y-3 text-sm text-gray-700 list-decimal list-inside">
                        <li><span class="font-semibold">Step 1:</span> Set <span class="font-mono">MIKROTIK_SCANNER_MODE=real</span>.</li>
                        <li><span class="font-semibold">Step 2:</span> Configure <span class="font-mono">PYTHON_BINARY</span>.</li>
                        <li><span class="font-semibold">Step 3:</span> Install Paramiko.</li>
                        <li><span class="font-semibold">Step 4:</span> Create and verify a dedicated MikroTik read-only SSH user; never use an administrator account.</li>
                        <li><span class="font-semibold">Step 5:</span> Add a MikroTik gateway in app.</li>
                        <li><span class="font-semibold">Step 6:</span> Run Test Connection.</li>
                        <li><span class="font-semibold">Step 7:</span> Run Scan for APs.</li>
                        <li><span class="font-semibold">Step 8:</span> Validate router identity, counts, and AP candidates against the physical site before confirming APs.</li>
                        <li><span class="font-semibold">Step 9:</span> Return to mock mode if testing is done.</li>
                    </ol>
                </div>
            </div>

            <div class="macho-card p-6">
                <h3 class="font-black text-slate-950">Run Scanner Check</h3>
                <p class="mt-2 text-sm text-gray-600">
                    This readiness page does not contact MikroTik hardware. To repeat these local environment checks from the terminal, run:
                </p>
                <pre class="mt-4 overflow-x-auto rounded-xl bg-slate-950 px-4 py-3 text-sm text-cyan-100">/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan macho:scanner-check</pre>
                <p class="mt-3 text-sm text-gray-500">
                    The command checks scanner mode, Python, Paramiko, script presence, and the read-only command guard without exposing credentials.
                    In real mode it also prints the safe field-trial sequence; it never contacts a gateway or changes MikroTik configuration.
                </p>
            </div>

            @else
            <div class="grid gap-4 md:grid-cols-2">
                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">Scanner</p>
                    <x-ui.status-badge class="mt-3" :status="$checks['available'] ? 'success' : 'warning'">
                        {{ $checks['available'] ? 'Available' : 'Unavailable' }}
                    </x-ui.status-badge>
                    @unless ($checks['available'])
                        <p class="mt-2 text-xs text-gray-500">Contact support if scans keep failing.</p>
                    @endunless
                </div>

                <div class="macho-kpi">
                    <p class="text-sm text-gray-500">MikroTik gateways</p>
                    <p class="mt-2 text-2xl font-bold text-gray-900">{{ $gatewayCount }}</p>
                    <p class="mt-2 text-xs text-gray-500">{{ $gatewayCount > 0 ? 'Run Test Connection from a site page.' : 'Add a gateway before real testing.' }}</p>
                </div>
            </div>
            @endif

            <div class="macho-card p-6">
                <h3 class="font-black text-slate-950">Allowed Read-only Commands</h3>
                <div class="macho-table macho-table-stacked mt-4 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="border-b text-left text-gray-500">
                                <th class="py-2 pr-6">Check</th>
                                <th class="py-2">Command</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @foreach ($checks['allowed_commands'] as $key => $command)
                                <tr>
                                    <td data-label="Check" class="py-3 pr-6 font-semibold text-gray-900">{{ str_replace('_', ' ', $key) }}</td>
                                    <td data-label="Command" class="py-3 font-mono text-gray-700">{{ $command }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
