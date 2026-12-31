@php
    $select = 'mt-1 block w-full text-sm';
    $filtered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : $value));
    $providerLabel = fn (string $provider) => match ($provider) {
        'manual' => 'Manual',
        'iotec' => 'iOtec (sandbox)',
        'simulator' => 'Simulator',
        default => ucfirst($provider),
    };
    $link = fn (array $changes) => route('payments.index', array_filter(array_merge($filters, $changes), fn ($v) => filled($v)));
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Billing</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Payments</h2>
                <p class="mt-2 text-sm">Track customer payments and record cash or bank receipts.</p>
            </div>
            <div class="macho-page-actions">
                @if (\Illuminate\Support\Facades\Route::has('exports.payments') && auth()->user()->can('payments.export'))
                    <a href="{{ route('exports.payments', array_filter($filters, fn ($value) => filled($value))) }}" class="macho-dark-action">Export CSV</a>
                @endif
                @can('integrations.manage')
                    <a href="{{ route('payments.gateway.edit') }}" class="macho-dark-action">Gateway settings</a>
                @endcan
                @can('payments.create')
                    <a href="{{ route('payments.create', $subscriber && ! $subscriber->trashed() ? ['subscriber_id' => $subscriber->id] : []) }}" class="macho-primary-action">New payment</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('payments.partials.flash')

            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            @include('payments.partials.gateway-notice')

            <x-ui.card>
                <form method="GET" action="{{ route('payments.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    @if ($subscriber)
                        <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                        <p class="text-sm text-slate-700 sm:col-span-2 lg:col-span-4">Showing payments for <strong>{{ $subscriber->name }}</strong> ({{ $subscriber->account_number }}).</p>
                    @endif
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Reference, receipt, account number, name or phone" />
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="{{ $select }}">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $label($status) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="method" value="Method" />
                        <select id="method" name="method" class="{{ $select }}">
                            <option value="">All methods</option>
                            @foreach ($methods as $method)
                                <option value="{{ $method->value }}" @selected(($filters['method'] ?? '') === $method->value)>{{ $label($method) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="purpose" value="Purpose" />
                        <select id="purpose" name="purpose" class="{{ $select }}">
                            <option value="">All purposes</option>
                            @foreach ($purposes as $purpose)
                                <option value="{{ $purpose->value }}" @selected(($filters['purpose'] ?? '') === $purpose->value)>{{ $label($purpose) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="provider" value="Source" />
                        <select id="provider" name="provider" class="{{ $select }}">
                            <option value="">All sources</option>
                            @foreach ($providers as $provider)
                                <option value="{{ $provider }}" @selected(($filters['provider'] ?? '') === $provider)>{{ $providerLabel($provider) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="from" value="From" />
                        <x-text-input id="from" name="from" type="date" class="mt-1 block w-full text-sm" :value="$filters['from'] ?? ''" />
                    </div>
                    <div>
                        <x-input-label for="to" value="To" />
                        <x-text-input id="to" name="to" type="date" class="mt-1 block w-full text-sm" :value="$filters['to'] ?? ''" />
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-4">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('payments.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <div x-data="{
                    updated: '',
                    failed: false,
                    async refresh() {
                        if (document.hidden) return;
                        try {
                            const response = await fetch(window.location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                            if (! response.ok || response.redirected) throw new Error();
                            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                            const next = page.querySelector('[data-payments-live]');
                            if (! next) throw new Error();
                            if (! this.$refs.live.contains(document.activeElement)) {
                                this.$refs.live.innerHTML = next.innerHTML;
                            }
                            this.failed = false;
                            this.updated = new Date().toLocaleTimeString([], { timeZone: @js($timezone) });
                        } catch (e) {
                            this.failed = true;
                        }
                    },
                }"
                x-init="setInterval(() => refresh(), {{ $refreshSeconds * 1000 }})"
                class="space-y-6">
                <p class="text-xs text-slate-500" aria-live="polite">
                    <span x-show="! failed">Refreshes every {{ $refreshSeconds }} seconds<span x-show="updated" x-text="' · last checked ' + updated"></span></span>
                    <span x-show="failed" style="display: none">Automatic refresh failed. Reload the page to see the latest payments.</span>
                </p>

                <div x-ref="live" data-payments-live class="space-y-6">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <x-ui.stat-card label="Unconfirmed"
                            :value="$summary['pending_total']?->format() ?? number_format($summary['pending_count'])"
                            :hint="$summary['pending_count'].' pending '.\Illuminate\Support\Str::plural('payment', $summary['pending_count'])"
                            :href="$link(['status' => 'pending'])" />
                        <x-ui.stat-card :label="$summary['confirmed_total'] ? 'Confirmed revenue' : 'Confirmed'"
                            :value="$summary['confirmed_total']?->format() ?? number_format($summary['confirmed_count'])"
                            :hint="$summary['confirmed_count'].' confirmed '.\Illuminate\Support\Str::plural('payment', $summary['confirmed_count'])"
                            :href="$link(['status' => 'confirmed'])" />
                        <x-ui.stat-card label="Failed" :value="number_format($summary['failed_count'])" :href="$link(['status' => 'failed'])" />
                    </div>

                    <x-ui.table-shell :title="$payments->total().' '.\Illuminate\Support\Str::plural('payment', $payments->total())" :subtitle="'Times shown in '.$timezone">
                        @if ($payments->isEmpty())
                            @if ($filtered)
                                <x-ui.empty-state label="Payments" title="No matching payments" message="Try a different search or clear the filters." action="Clear filters" :href="route('payments.index')" />
                            @elseif (auth()->user()->can('payments.create'))
                                <x-ui.empty-state label="Payments" title="No payments yet" message="Collect a mobile money payment or record a cash or bank receipt." action="New payment" :href="route('payments.create')" />
                            @else
                                <x-ui.empty-state label="Payments" title="No payments yet" message="Customer payments will appear here." />
                            @endif
                        @else
                            <div class="macho-table macho-table-stacked">
                                <table class="w-full">
                                    <thead>
                                        <tr>
                                            <th>Payment</th>
                                            <th>Subscriber</th>
                                            <th>Amount</th>
                                            <th>Method</th>
                                            <th>Purpose</th>
                                            <th>Status</th>
                                            <th>Created</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($payments as $payment)
                                            <tr>
                                                <td data-label="Payment">
                                                    <a href="{{ route('payments.show', $payment) }}" class="macho-inline-link font-semibold">{{ $payment->receipt_number ?? '#'.$payment->id }}</a>
                                                    <div class="font-mono text-xs text-slate-500">{{ \Illuminate\Support\Str::limit($payment->reference, 8, '') }}</div>
                                                    <div class="mt-1 sm:hidden">@include('payments.partials.status')</div>
                                                </td>
                                                <td data-label="Subscriber">
                                                    @if ($payment->subscriber)
                                                        {{ $payment->subscriber->name }}
                                                        <div class="text-xs text-slate-500">{{ $payment->subscriber->account_number }}</div>
                                                    @else
                                                        <span class="text-slate-500">Unmatched</span>
                                                        @if ($payment->payer_reference)
                                                            <div class="text-xs text-slate-500">{{ $payment->payer_reference }}</div>
                                                        @endif
                                                    @endif
                                                </td>
                                                <td data-label="Amount" class="whitespace-nowrap font-semibold">{{ $payment->amount()->format() }}</td>
                                                <td data-label="Method">
                                                    {{ $label($payment->method) }}
                                                    @if ($payment->payer_phone)
                                                        <div class="whitespace-nowrap text-xs text-slate-500">{{ $payment->payer_phone }}</div>
                                                    @endif
                                                </td>
                                                <td data-label="Purpose">
                                                    {{ $label($payment->purpose) }}
                                                    @if ($payment->package)
                                                        <div class="text-xs text-slate-500">{{ $payment->package->name }}{{ $payment->package->trashed() ? ' (archived)' : '' }}</div>
                                                    @endif
                                                </td>
                                                <td data-label="Status" class="whitespace-nowrap">@include('payments.partials.status')</td>
                                                <td data-label="Created" class="whitespace-nowrap">{{ $payment->created_at?->setTimezone($timezone)->format('j M Y, H:i') }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <x-ui.pagination :items="$payments" />
                        @endif
                    </x-ui.table-shell>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
