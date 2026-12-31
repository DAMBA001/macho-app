<x-app-layout>
    @php
        $planPositioning = [
            'starter' => [
                'audience' => 'For a first monitored site or early field trial.',
                'upgrade' => 'Move to Growth ISP when you need continuous monitoring, alerts, or more capacity.',
            ],
            'growth' => [
                'audience' => 'For a growing ISP with multiple sites and active field operations.',
                'upgrade' => 'Move to Pro ISP when reporting and larger multi-site capacity become necessary.',
            ],
            'pro_isp' => [
                'audience' => 'For mature multi-site operators that need reports and broad operational visibility.',
                'upgrade' => 'Contact sales for custom operational limits when this plan is no longer enough.',
            ],
        ];
    @endphp

    <x-slot name="header">
        <div class="flex items-center justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Plan and usage</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Billing
                </h2>
                <p class="mt-2 text-sm">
                    Business-ready plan limits and account usage. Payment integration is coming later; no live payment is connected here.
                </p>
            </div>

            <a href="{{ route('dashboard') }}"
               class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                Dashboard
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($summary && ! $summary['has_access'])
                <x-ui.alert-banner tone="danger">{{ $summary['access_message'] }}</x-ui.alert-banner>
            @endif

            <div class="macho-card-dark macho-purple-wash">
                <div class="p-6">
                    <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-4">
                        <div>
                            <p class="text-sm text-slate-400">Current plan</p>
                            <h3 class="mt-1 text-3xl font-black text-white">
                                {{ $summary['plan_name'] ?? 'No Plan' }}
                            </h3>
                            <p class="mt-2 text-sm text-slate-300">
                                {{ $account?->company_name ?? 'Your account' }}
                            </p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <span class="macho-badge border-cyan-300/30 bg-cyan-400/10 text-cyan-100">
                                    Subscription: {{ ucfirst($summary['subscription_status'] ?? 'none') }}
                                </span>
                                @if ($summary['expires_at'] ?? null)
                                    <span class="macho-badge border-amber-300/30 bg-amber-400/10 text-amber-100">
                                        {{ ! $summary['has_access'] ? 'Ended' : (($summary['subscription_status'] ?? null) === 'trial' ? 'Trial ends' : 'Ends') }}
                                        {{ $summary['expires_at']->copy()->timezone($account?->timezone ?? 'UTC')->format('j M Y') }}
                                    </span>
                                @endif
                                <span class="macho-badge border-violet-300/30 bg-violet-400/10 text-violet-100">
                                    Payments not connected yet
                                </span>
                            </div>
                        </div>

                        <button type="button"
                                class="macho-secondary-action border-white/20 bg-white/10 text-white opacity-70 cursor-not-allowed">
                            Upgrade coming soon
                        </button>
                    </div>

                    <div class="mt-6 grid grid-cols-1 md:grid-cols-3 gap-4">
                        @foreach (['sites' => 'Sites', 'mikrotiks' => 'MikroTik gateways', 'aps' => 'Confirmed APs'] as $key => $label)
                            <div class="rounded-xl border border-white/10 bg-white/5 p-4">
                                <div class="flex items-center justify-between gap-3">
                                    <p class="text-sm text-slate-400">{{ $label }}</p>
                                    <span class="text-xs font-bold text-cyan-200">{{ $summary[$key]['remaining'] ?? 0 }} left</span>
                                </div>
                                <p class="mt-2 text-3xl font-black text-white">
                                    {{ $summary[$key]['used'] ?? 0 }} / {{ $summary[$key]['max'] ?? 0 }}
                                </p>
                                <x-ui.progress-bar class="mt-3" :value="$summary[$key]['percentage'] ?? 0" />
                                @if ($summary[$key]['warning'] ?? null)
                                    <p class="mt-3 text-xs font-bold text-amber-200">{{ $summary[$key]['warning'] }}</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-6 grid gap-4 lg:grid-cols-[.8fr_1.2fr]">
                        <div class="flex items-center gap-4 rounded-xl border border-white/10 bg-white/5 p-4">
                            <x-ui.progress-ring :value="$summary['sites']['percentage'] ?? 0" class="bg-white/10" />
                            <div>
                                <p class="font-black text-white">Site capacity signal</p>
                                <p class="mt-1 text-sm text-slate-300">Usage is tracked live against the active account plan limit.</p>
                            </div>
                        </div>
                        <div class="rounded-xl border border-cyan-300/20 bg-cyan-400/10 p-4">
                            <p class="text-sm font-black text-cyan-100">Recommended next step</p>
                            <p class="mt-1 text-sm leading-6 text-slate-200">{{ $summary['upgrade_recommendation'] ?? 'Review plan capacity before adding more sites, gateways, or APs.' }}</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @foreach ($plans as $plan)
                    <div class="macho-card relative overflow-hidden p-6 {{ ($summary['plan']?->id ?? null) === $plan->id ? 'border-violet-400 ring-4 ring-violet-100 macho-purple-glow' : '' }}">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-lg font-bold text-gray-900">{{ $plan->name }}</h3>
                                <p class="mt-1 text-sm text-gray-500">{{ $plan->formattedPrice() }}</p>
                                <p class="mt-2 text-sm leading-6 text-gray-600">{{ $planPositioning[$plan->slug]['audience'] ?? 'For account capacity planning.' }}</p>
                            </div>

                            @if (($summary['plan']?->id ?? null) === $plan->id)
                                <span class="macho-badge bg-cyan-100 text-cyan-800">
                                    Current
                                </span>
                            @endif
                        </div>

                        <dl class="mt-5 space-y-2 text-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-gray-500">Sites</dt>
                                <dd class="font-semibold text-gray-900">{{ $plan->max_sites }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-gray-500">MikroTik gateways</dt>
                                <dd class="font-semibold text-gray-900">{{ $plan->max_mikrotiks }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-gray-500">APs</dt>
                                <dd class="font-semibold text-gray-900">{{ $plan->max_aps }}</dd>
                            </div>
                        </dl>

                        @if (($summary['plan']?->id ?? null) === $plan->id && $plan->max_sites > 0)
                            <div class="mt-5"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Site capacity used</p><x-ui.progress-bar class="mt-2" :value="(($summary['sites']['used'] ?? 0) / $plan->max_sites) * 100" /></div>
                        @endif

                        <ul class="mt-5 space-y-2 text-sm text-slate-600">
                            <li>• Continuous monitoring: {{ $plan->supports_continuous_monitoring ? 'Included' : 'Not included' }}</li>
                            <li>• Alerts: {{ $plan->supports_alerts ? 'Included' : 'Not included' }}</li>
                            <li>• Reports: {{ $plan->supports_reports ? 'Included' : 'Not included' }}</li>
                            <li>• Team access remains role-aware inside the account.</li>
                        </ul>

                        <p class="mt-4 text-xs leading-5 text-slate-500">{{ $planPositioning[$plan->slug]['upgrade'] ?? 'Use this plan as a safe capacity checkpoint.' }}</p>

                        <button type="button"
                                class="macho-secondary-action mt-6 w-full cursor-not-allowed opacity-70">
                            {{ $plan->slug === 'pro_isp' ? 'Contact sales' : 'Upgrade coming soon' }}
                        </button>
                    </div>
                @endforeach
            </div>

            <div class="macho-card-dark">
                <div class="p-6">
                    <p class="macho-section-title text-cyan-300">Free scan and trial policy</p>
                    <h3 class="mt-2 text-2xl font-black text-white">One safe free scan per MikroTik fingerprint</h3>
                    <div class="mt-4 grid gap-3 md:grid-cols-3">
                        <p class="rounded-xl border border-white/10 bg-white/5 p-4 text-sm leading-6 text-slate-300">The free scan is tied to the MikroTik gateway fingerprint, not only the email address or account name.</p>
                        <p class="rounded-xl border border-white/10 bg-white/5 p-4 text-sm leading-6 text-slate-300">Changing email/account should not bypass fingerprint protection once that gateway has used its free scan.</p>
                        <p class="rounded-xl border border-white/10 bg-white/5 p-4 text-sm leading-6 text-slate-300">Subscription plans unlock continued scanning and monitoring depending on the active plan. Demo mode is local/demo only.</p>
                    </div>
                </div>
            </div>

            <div class="macho-card">
                <div class="p-6">
                    <h3 class="text-lg font-bold text-gray-900">Feature comparison</h3>

                    <div class="macho-table macho-table-stacked macho-table-matrix mt-4">
                        <table class="min-w-full text-sm">
                            <thead>
                            <tr class="border-b">
                                <th class="text-left py-3 pr-6">Feature</th>
                                @foreach ($plans as $plan)
                                    <th class="text-left py-3 pr-6">{{ $plan->name }}</th>
                                @endforeach
                            </tr>
                            </thead>
                            <tbody>
                            <tr class="border-b">
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">Site limit</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">{{ $plan->max_sites }}</td>
                                @endforeach
                            </tr>
                            <tr class="border-b">
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">MikroTik gateway limit</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">{{ $plan->max_mikrotiks }}</td>
                                @endforeach
                            </tr>
                            <tr class="border-b">
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">AP limit</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">{{ $plan->max_aps }}</td>
                                @endforeach
                            </tr>
                            <tr class="border-b">
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">Continuous monitoring</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">{{ $plan->supports_continuous_monitoring ? 'Yes' : 'No' }}</td>
                                @endforeach
                            </tr>
                            <tr class="border-b">
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">Alerts</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">{{ $plan->supports_alerts ? 'Yes' : 'No' }}</td>
                                @endforeach
                            </tr>
                            <tr>
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">Reports</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">{{ $plan->supports_reports ? 'Yes' : 'No' }}</td>
                                @endforeach
                            </tr>
                            <tr>
                                <td data-label="Feature" class="py-3 pr-6 text-gray-500">Payment status</td>
                                @foreach ($plans as $plan)
                                    <td data-label="{{ $plan->name }}" class="py-3 pr-6 font-semibold">Coming later</td>
                                @endforeach
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
