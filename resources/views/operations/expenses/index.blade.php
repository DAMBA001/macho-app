@use('App\Services\Operations\OperationsWorkspace')
@use('Carbon\CarbonImmutable')
@php
    $select = 'mt-1 block w-full text-sm';
    $active = array_filter($filters, fn ($value) => filled($value));
    $filtered = array_diff_key($active, ['period' => true]) !== [];
    $link = fn (array $changes) => route('expenses.index', array_filter(array_merge($active, $changes), fn ($v) => filled($v)));
    $count = fn (int $n) => number_format($n).' '.\Illuminate\Support\Str::plural('expense', $n);
    $now = CarbonImmutable::parse($today);
    $lastMonth = $now->subMonthNoOverflow();
    $presets = [
        'This month' => [$now->startOfMonth(), $now->endOfMonth()],
        'Last month' => [$lastMonth->startOfMonth(), $lastMonth->endOfMonth()],
        'This year' => [$now->startOfYear(), $now->endOfYear()],
    ];
    $range = match (true) {
        isset($active['from'], $active['to']) => CarbonImmutable::parse($active['from'])->format('j M Y').' – '.CarbonImmutable::parse($active['to'])->format('j M Y'),
        isset($active['from']) => 'Since '.CarbonImmutable::parse($active['from'])->format('j M Y'),
        isset($active['to']) => 'Up to '.CarbonImmutable::parse($active['to'])->format('j M Y'),
        default => 'All time',
    };
    $top = $summary['categories'][0] ?? null;
    $shownPeriods = array_slice($summary['periods'], 0, 12);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Operations</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Expenses</h2>
                <p class="mt-2 text-sm">Record what the business spends and see where it goes.</p>
            </div>
            <div class="macho-page-actions">
                @can('expenses.manage')
                    <a href="{{ route('expenses.create') }}" class="macho-primary-action">Add expense</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('operations.partials.flash')

            <x-ui.card>
                <form method="GET" action="{{ route('expenses.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Description or reference" />
                    </div>
                    <div>
                        <x-input-label for="category" value="Category" />
                        <select id="category" name="category" class="{{ $select }}">
                            <option value="">All categories</option>
                            @foreach ($categories as $key => $label)
                                <option value="{{ $key }}" @selected(($filters['category'] ?? '') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="method" value="Method" />
                        <select id="method" name="method" class="{{ $select }}">
                            <option value="">All methods</option>
                            @foreach ($methods as $key => $label)
                                <option value="{{ $key }}" @selected(($filters['method'] ?? '') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="site_id" value="Site" />
                        <select id="site_id" name="site_id" class="{{ $select }}">
                            <option value="">All sites</option>
                            @foreach ($sites as $site)
                                <option value="{{ $site->id }}" @selected((string) ($filters['site_id'] ?? '') === (string) $site->id)>{{ $site->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="receipt" value="Receipt" />
                        <select id="receipt" name="receipt" class="{{ $select }}">
                            <option value="">Any</option>
                            <option value="with" @selected(($filters['receipt'] ?? '') === 'with')>With receipt</option>
                            <option value="without" @selected(($filters['receipt'] ?? '') === 'without')>Without receipt</option>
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
                    <div>
                        <x-input-label for="period" value="Group totals by" />
                        <select id="period" name="period" class="{{ $select }}">
                            @foreach ($periods as $key => $label)
                                <option value="{{ $key }}" @selected($period === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex flex-wrap items-center gap-4 sm:col-span-2 lg:col-span-3">
                        <x-primary-button>Apply filters</x-primary-button>
                        @foreach ($presets as $label => [$start, $end])
                            <a href="{{ $link(['from' => $start->toDateString(), 'to' => $end->toDateString()]) }}" class="macho-inline-link text-sm"
                                x-data @click.prevent="$el.closest('form').from.value = '{{ $start->toDateString() }}'; $el.closest('form').to.value = '{{ $end->toDateString() }}'; $el.closest('form').requestSubmit()">{{ $label }}</a>
                        @endforeach
                        @if ($filtered)
                            <a href="{{ route('expenses.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Total spent" :value="collect($summary['totals'])->map->format()->implode(' + ')" :hint="$range" />
                <x-ui.stat-card label="Expenses" :value="number_format($summary['count'])" :hint="$filtered ? 'Matching the filters' : 'Recorded so far'" />
                <x-ui.stat-card label="Largest category" :value="$top ? OperationsWorkspace::label('expenses.categories', $top['category']) : '—'"
                    :hint="$top ? $top['total']->format() : null" :href="$top ? $link(['category' => $top['category']]) : null" />
            </div>

            @if ($summary['count'] > 0)
                <div class="grid gap-6 lg:grid-cols-2">
                    <x-ui.table-shell title="By category" :subtitle="$range" data-totals="category">
                        <div class="macho-table macho-table-stacked">
                            <table class="w-full">
                                <thead>
                                    <tr><th>Category</th><th class="text-right">Count</th><th class="text-right">Total</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($summary['categories'] as $row)
                                        <tr>
                                            <td data-label="Category"><a href="{{ $link(['category' => $row['category']]) }}" class="macho-inline-link">{{ OperationsWorkspace::label('expenses.categories', $row['category']) }}</a></td>
                                            <td data-label="Count" class="text-right">{{ number_format($row['count']) }}</td>
                                            <td data-label="Total" class="whitespace-nowrap text-right font-semibold">{{ $row['total']->format() }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-ui.table-shell>

                    <x-ui.table-shell :title="'By '.strtolower($periods[$period])"
                        :subtitle="count($summary['periods']) > count($shownPeriods) ? 'Latest '.count($shownPeriods).' of '.count($summary['periods']).' periods' : $range" data-totals="period">
                        <div class="macho-table macho-table-stacked">
                            <table class="w-full">
                                <thead>
                                    <tr><th>Period</th><th class="text-right">Count</th><th class="text-right">Total</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($shownPeriods as $row)
                                        <tr>
                                            <td data-label="Period"><a href="{{ $link(['from' => max($row['from'], $active['from'] ?? $row['from']), 'to' => min($row['to'], $active['to'] ?? $row['to'])]) }}" class="macho-inline-link">{{ $row['label'] }}</a></td>
                                            <td data-label="Count" class="text-right">{{ number_format($row['count']) }}</td>
                                            <td data-label="Total" class="whitespace-nowrap text-right font-semibold">{{ $row['total']->format() }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-ui.table-shell>
                </div>
            @endif

            <x-ui.table-shell :title="$count($expenses->total())" :subtitle="'Dates shown in '.$timezone">
                @if ($expenses->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Expenses" title="No matching expenses" message="Try a different search or clear the filters." action="Clear filters" :href="route('expenses.index')" />
                    @elseif (auth()->user()->can('expenses.manage'))
                        <x-ui.empty-state label="Expenses" title="No expenses yet" message="Record bandwidth, equipment and other running costs to see where money goes." action="Add expense" :href="route('expenses.create')" />
                    @else
                        <x-ui.empty-state label="Expenses" title="No expenses yet" message="Business expenses will appear here." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Description</th>
                                    <th>Category</th>
                                    <th>Method</th>
                                    <th>Site</th>
                                    <th>Receipt</th>
                                    <th class="text-right">Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($expenses as $expense)
                                    <tr>
                                        <td data-label="Date" class="whitespace-nowrap">{{ $expense->incurred_at->setTimezone($timezone)->format('j M Y') }}</td>
                                        <td data-label="Description">
                                            <a href="{{ route('expenses.show', $expense) }}" class="macho-inline-link">{{ $expense->description ?: 'Expense #'.$expense->id }}</a>
                                            @if ($expense->reference)
                                                <div class="text-xs text-slate-500">{{ $expense->reference }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Category">{{ OperationsWorkspace::label('expenses.categories', $expense->category) }}</td>
                                        <td data-label="Method">{{ OperationsWorkspace::label('expenses.methods', $expense->method) }}</td>
                                        <td data-label="Site">{{ $expense->site?->name ?? '—' }}</td>
                                        <td data-label="Receipt">
                                            @if ($expense->hasReceipt())
                                                <a href="{{ route('expenses.receipt', $expense) }}" class="macho-inline-link text-sm" target="_blank" rel="noopener">View</a>
                                            @else
                                                <span class="text-slate-400">None</span>
                                            @endif
                                        </td>
                                        <td data-label="Amount" class="whitespace-nowrap text-right font-semibold">{{ $expense->amount()->format() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$expenses" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
