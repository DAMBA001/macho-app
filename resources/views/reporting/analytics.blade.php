@use('App\Support\Money')
@use('Illuminate\Support\Str')
@php
    $from = $period->from->toDateString();
    $to = $period->to->toDateString();
    $lastMonth = $today->subMonthNoOverflow();
    $presets = [
        'Today' => [$today, $today],
        'Last 7 days' => [$today->subDays(6), $today],
        'Last 30 days' => [$today->subDays(29), $today],
        'This month' => [$today->startOfMonth(), $today],
        'Last month' => [$lastMonth->startOfMonth(), $lastMonth->endOfMonth()],
        'This year' => [$today->startOfYear(), $today],
    ];
    $money = fn (int $value) => (new Money($value, $currency))->format();
    $grouping = 'By '.$period->granularity().' · '.$period->label();
    $cards = ($summary ? 2 : 0) + ($newSubscribers !== null ? 1 : 0) + ($profitAndLoss ? 1 : 0);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Reporting</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Analytics</h2>
            <p class="mt-2 text-sm">Revenue and subscriber trends for {{ $period->label() }}. Dates are in {{ $period->timezone }}.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
            @endif
            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif
            @if ($rangeError)
                <x-ui.alert-banner tone="danger">{{ $rangeError }} Showing {{ $period->label() }} instead.</x-ui.alert-banner>
            @endif

            <x-ui.card style="background: #fff">
                <form method="GET" action="{{ route('analytics.index') }}" class="grid gap-4 sm:grid-cols-3 sm:items-end">
                    <div>
                        <x-input-label for="from" value="From" />
                        <x-text-input id="from" name="from" type="date" class="mt-1 block w-full text-sm" :value="$from" required />
                    </div>
                    <div>
                        <x-input-label for="to" value="To" />
                        <x-text-input id="to" name="to" type="date" class="mt-1 block w-full text-sm" :value="$to" required />
                    </div>
                    <div>
                        <x-primary-button>Apply range</x-primary-button>
                    </div>
                </form>
                <nav class="mt-4 flex flex-wrap gap-2" aria-label="Quick date ranges">
                    @foreach ($presets as $label => [$start, $end])
                        @php $current = $start->toDateString() === $from && $end->toDateString() === $to; @endphp
                        <a href="{{ route('analytics.index', ['from' => $start->toDateString(), 'to' => $end->toDateString()]) }}"
                            @if ($current) aria-current="true" @endif
                            class="rounded-full border px-3 py-1 text-xs font-bold {{ $current ? 'border-cyan-500 bg-cyan-50 text-cyan-800' : 'border-slate-200 text-slate-600 hover:border-cyan-300' }}">{{ $label }}</a>
                    @endforeach
                </nav>
            </x-ui.card>

            @if ($cards === 0)
                <x-ui.empty-state label="Analytics" title="No reports available" message="Your role needs access to revenue or subscribers to see analytics." />
            @else
                <div class="grid gap-4 sm:grid-cols-2 {{ $cards >= 4 ? 'xl:grid-cols-4' : ($cards === 3 ? 'lg:grid-cols-3' : '') }}">
                    @if ($summary)
                        <x-ui.stat-card label="Revenue" :value="$summary['revenue']->format()" hint="After reversals" data-report="revenue-total" />
                        <x-ui.stat-card label="Payments" :value="number_format($summary['payments'])"
                            :hint="$summary['reversals'] > 0 ? number_format($summary['reversals']).' '.Str::plural('reversal', $summary['reversals']).' · '.$summary['reversed']->format() : 'No reversals'" />
                    @endif
                    @if ($newSubscribers !== null)
                        <x-ui.stat-card label="New subscribers" :value="number_format($newSubscribers)" hint="Added in this range" data-report="new-subscribers-total" />
                    @endif
                    @if ($profitAndLoss)
                        <x-ui.stat-card label="Profit" :value="$profitAndLoss['profit']->format()" :hint="'Expenses '.$profitAndLoss['expenses']->format()" />
                    @endif
                </div>
            @endif

            @if ($revenueSeries !== null || $subscriberSeries !== null)
                <div class="grid gap-6 {{ $revenueSeries !== null && $subscriberSeries !== null ? 'lg:grid-cols-2' : '' }}">
                    @if ($revenueSeries !== null)
                        <x-ui.card title="Revenue" :subtitle="$grouping">
                            @include('reporting.partials.chart', ['name' => 'revenue', 'label' => 'Revenue over time', 'series' => $revenueSeries, 'color' => '#0891b2', 'format' => $money])
                        </x-ui.card>
                    @endif
                    @if ($subscriberSeries !== null)
                        <x-ui.card title="New subscribers" :subtitle="$grouping">
                            @include('reporting.partials.chart', ['name' => 'subscribers', 'label' => 'New subscribers over time', 'series' => $subscriberSeries, 'color' => '#7c3aed', 'format' => fn (int $value) => number_format($value)])
                        </x-ui.card>
                    @endif
                </div>
            @endif

            @if ($summary)
                <div class="grid gap-6 lg:grid-cols-2">
                    @include('reporting.partials.breakdown', ['name' => 'packages', 'title' => 'Top packages', 'subtitle' => 'By revenue received', 'heading' => 'Package', 'rows' => $packages, 'empty' => 'No package sales'])
                    @include('reporting.partials.breakdown', ['name' => 'methods', 'title' => 'Payment methods', 'subtitle' => 'How customers paid', 'heading' => 'Method', 'rows' => $methods, 'empty' => 'No payments'])
                </div>

                @include('reporting.partials.breakdown', ['name' => 'routers', 'title' => 'Payments per router', 'subtitle' => 'Collected through each router', 'heading' => 'Router', 'rows' => $routers, 'empty' => 'No payments collected'])
            @endif

            @if ($profitAndLoss)
                <x-ui.table-shell title="Profit and loss per site" subtitle="Revenue goes to the subscriber's site, or else the site of the payment's router." data-report="profit-and-loss">
                    @if ($profitAndLoss['rows'] === [])
                        <x-ui.empty-state label="Profit and loss" title="Nothing to report" message="Revenue and expenses in this date range will appear here." />
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="w-full">
                                <thead>
                                    <tr>
                                        <th>Site</th>
                                        <th style="text-align: right">Revenue</th>
                                        <th style="text-align: right">Expenses</th>
                                        <th style="text-align: right">Profit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ([...$profitAndLoss['rows'], ['name' => 'Total', 'revenue' => $profitAndLoss['revenue'], 'expenses' => $profitAndLoss['expenses'], 'profit' => $profitAndLoss['profit'], 'total' => true]] as $row)
                                        <tr @class(['bg-slate-50 font-bold' => $row['total'] ?? false])>
                                            <td data-label="Site" class="font-semibold text-slate-900">{{ $row['name'] }}</td>
                                            <td data-label="Revenue" class="whitespace-nowrap text-right">{{ $row['revenue']->format() }}</td>
                                            <td data-label="Expenses" class="whitespace-nowrap text-right">{{ $row['expenses']->format() }}</td>
                                            <td data-label="Profit" class="whitespace-nowrap text-right font-semibold {{ $row['profit']->minor < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $row['profit']->format() }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-ui.table-shell>
            @endif

            @if ($dailySales)
                @php $chosen = array_map('intval', (array) old('recipient_ids', $errors->any() ? [] : $dailySales['recipients'])); @endphp
                <x-ui.card title="Daily sales email" subtitle="Each day, the chosen staff receive the previous day's sales." id="daily-sales" data-report="daily-sales">
                    @unless ($dailySales['enabled'])
                        <x-ui.alert-banner tone="warning" class="mb-4">Daily sales emails are turned off for this platform.</x-ui.alert-banner>
                    @endunless
                    <form method="POST" action="{{ route('analytics.daily-sales.update') }}" class="space-y-5">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="from" value="{{ $from }}">
                        <input type="hidden" name="to" value="{{ $to }}">
                        <fieldset>
                            <legend class="macho-form-label">Recipients</legend>
                            <p class="mt-1 text-sm text-slate-500">Only active staff who can view revenue are listed. Leave everyone unchecked to turn the email off.</p>
                            <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach ($dailySales['staff'] as $member)
                                    <label class="flex items-center gap-3 rounded-xl border border-slate-200 px-3 py-2 text-sm">
                                        <input type="checkbox" name="recipient_ids[]" value="{{ $member->id }}" class="rounded border-slate-300 text-cyan-600" @checked(in_array((int) $member->id, $chosen, true))>
                                        <span class="min-w-0">
                                            <span class="block truncate font-semibold text-slate-900">{{ $member->name }}</span>
                                            <span class="block truncate text-xs text-slate-500">{{ ucfirst($member->role) }} · {{ $member->email }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <div class="max-w-xs">
                            <x-input-label for="hour" value="Send at" />
                            <select id="hour" name="hour" class="mt-1 block w-full text-sm">
                                @for ($hour = 0; $hour < 24; $hour++)
                                    <option value="{{ $hour }}" @selected((int) old('hour', $dailySales['hour']) === $hour)>{{ sprintf('%02d:00', $hour) }}</option>
                                @endfor
                            </select>
                            <p class="mt-1 text-xs text-slate-500">{{ $period->timezone }} time.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-4">
                            <x-primary-button>Save email settings</x-primary-button>
                            @if (is_string($dailySales['lastSent']))
                                <span class="text-xs text-slate-500">Last email covered {{ $dailySales['lastSent'] }}.</span>
                            @endif
                        </div>
                    </form>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
