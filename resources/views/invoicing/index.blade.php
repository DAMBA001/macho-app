@php
    $select = 'mt-1 block w-full text-sm';
    $filtered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
    $day = fn ($date) => $date?->setTimezone($timezone)->format('j M Y');
    $link = fn (array $changes) => route('invoices.index', array_filter(array_merge($filters, $changes), fn ($v) => filled($v)));
    $count = fn (int $n) => number_format($n).' '.\Illuminate\Support\Str::plural('invoice', $n);
    $createUrl = route('invoices.create', $subscriber && ! $subscriber->trashed() ? ['subscriber_id' => $subscriber->id] : []);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Billing</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Invoices</h2>
                <p class="mt-2 text-sm">Bill subscribers and follow up on what they owe.</p>
            </div>
            <div class="macho-page-actions">
                @can('invoices.manage')
                    <a href="{{ route('invoices.settings.edit') }}" class="macho-dark-action">Invoice settings</a>
                    <a href="{{ $createUrl }}" class="macho-primary-action">New invoice</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('invoicing.partials.flash')

            <x-ui.card>
                <form method="GET" action="{{ route('invoices.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    @if ($subscriber)
                        <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                        <p class="text-sm text-slate-700 sm:col-span-2 lg:col-span-4">Showing invoices for <strong>{{ $subscriber->name }}</strong> ({{ $subscriber->account_number }}).</p>
                    @endif
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Invoice number, name, account number or phone" />
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="{{ $select }}">
                            <option value="">All statuses</option>
                            <option value="open" @selected(($filters['status'] ?? '') === 'open')>All open</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ ucfirst($status->value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="kind" value="Type" />
                        <select id="kind" name="kind" class="{{ $select }}">
                            <option value="">All types</option>
                            <option value="renewal" @selected(($filters['kind'] ?? '') === 'renewal')>Renewal</option>
                            <option value="manual" @selected(($filters['kind'] ?? '') === 'manual')>Itemized</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label for="from" value="Issued from" />
                        <x-text-input id="from" name="from" type="date" class="mt-1 block w-full text-sm" :value="$filters['from'] ?? ''" />
                    </div>
                    <div>
                        <x-input-label for="to" value="Issued to" />
                        <x-text-input id="to" name="to" type="date" class="mt-1 block w-full text-sm" :value="$filters['to'] ?? ''" />
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('invoices.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card :label="$summary['open_total'] ? 'Outstanding' : 'Open'"
                    :value="$summary['open_total']?->format() ?? number_format($summary['open_count'])"
                    :hint="$count($summary['open_count']).' open'" :href="$link(['status' => 'open'])" />
                <x-ui.stat-card label="Overdue"
                    :value="$summary['overdue_total']?->format() ?? number_format($summary['overdue_count'])"
                    :hint="$count($summary['overdue_count']).' overdue'" :href="$link(['status' => 'overdue'])" />
                <x-ui.stat-card :label="$summary['paid_total'] ? 'Collected' : 'Paid'"
                    :value="$summary['paid_total']?->format() ?? number_format($summary['paid_count'])"
                    :hint="$count($summary['paid_count']).' paid'" :href="$link(['status' => 'paid'])" />
            </div>

            <x-ui.table-shell :title="$count($invoices->total())" :subtitle="'Dates shown in '.$timezone">
                @if ($invoices->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Invoices" title="No matching invoices" message="Try a different search or clear the filters." action="Clear filters" :href="route('invoices.index')" />
                    @elseif (auth()->user()->can('invoices.manage'))
                        <x-ui.empty-state label="Invoices" title="No invoices yet" message="Issue an itemized invoice, or let renewal invoices go out before PPPoE service ends." action="New invoice" :href="$createUrl" />
                    @else
                        <x-ui.empty-state label="Invoices" title="No invoices yet" message="Subscriber invoices will appear here." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Invoice</th>
                                    <th>Subscriber</th>
                                    <th>Issued</th>
                                    <th>Due</th>
                                    <th class="text-right">Total</th>
                                    <th class="text-right">Balance</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($invoices as $invoice)
                                    <tr>
                                        <td data-label="Invoice" class="whitespace-nowrap">
                                            <a href="{{ route('invoices.show', $invoice) }}" class="macho-inline-link">{{ $invoice->number }}</a>
                                            <div class="text-xs text-slate-500">{{ $invoice->renews_service ? 'Renewal' : 'Itemized' }}</div>
                                        </td>
                                        <td data-label="Subscriber">
                                            <span class="font-bold text-slate-950">{{ $invoice->subscriber?->name ?? '—' }}</span>
                                            <div class="text-xs text-slate-500">{{ $invoice->subscriber?->account_number }}</div>
                                        </td>
                                        <td data-label="Issued" class="whitespace-nowrap">{{ $day($invoice->issued_at) }}</td>
                                        <td data-label="Due" class="whitespace-nowrap">{{ $day($invoice->due_at) }}</td>
                                        <td data-label="Total" class="whitespace-nowrap text-right">{{ $invoice->total()->format() }}</td>
                                        <td data-label="Balance" class="whitespace-nowrap text-right">{{ $invoice->isOpen() ? $invoice->balance()->format() : '—' }}</td>
                                        <td data-label="Status">@include('invoicing.partials.status')</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$invoices" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
