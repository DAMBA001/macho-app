@php
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : (string) $value));
    $typeLabel = fn ($type) => match ($type) { \App\Enums\SubscriberType::Pppoe => 'PPPoE', \App\Enums\SubscriberType::Binding => 'IP/MAC binding', default => ucfirst($type->value) };
    $scope = \Illuminate\Support\Arr::join($groups, ', ', ' and ');
    $total = collect($results)->sum(fn ($group) => $group['items']->count());
    $summary = fn (array $group, string $noun) => $group['more']
        ? "First {$limit} matching {$noun}"
        : $group['items']->count().' matching '.\Illuminate\Support\Str::plural(rtrim($noun, 's'), $group['items']->count());
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Search</h2>
            <p class="mt-2 text-sm">{{ $groups === [] ? 'Your role has no records to search.' : "Find {$scope} in one place." }}</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($problem)
                <x-ui.alert-banner tone="danger">{{ $problem }}</x-ui.alert-banner>
            @endif

            @if ($groups === [])
                <x-ui.card>
                    <x-ui.empty-state label="Search" title="Nothing to search" message="Ask a workspace owner for access to subscribers, payments or routers." />
                </x-ui.card>
            @else
                <x-ui.card>
                    <form method="GET" action="{{ route('search.index') }}" role="search" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div class="flex-1">
                            <x-input-label for="search-q" value="Search" />
                            <x-text-input id="search-q" name="q" type="search" maxlength="100" class="mt-1 block w-full text-sm" :value="$term" placeholder="Name, account number, phone, receipt or router" />
                        </div>
                        <x-primary-button>Search</x-primary-button>
                    </form>
                </x-ui.card>

                @if ($term === '')
                    <x-ui.card>
                        <x-ui.empty-state label="Search" title="Start a search" :message="'Enter a name, number or address to search '.$scope.'.'" />
                    </x-ui.card>
                @elseif ($total === 0)
                    <x-ui.card>
                        <x-ui.empty-state label="Search" title="No results" :message="'Nothing matches “'.$term.'”. Try a shorter or different search.'" />
                    </x-ui.card>
                @else
                    @isset($results['subscribers'])
                        @php $group = $results['subscribers']; @endphp
                        <x-ui.table-shell data-search-group="subscribers" title="Subscribers" :subtitle="$summary($group, 'subscribers')">
                            @if ($group['items']->isEmpty())
                                <p class="text-sm text-slate-500">No subscribers match this search.</p>
                            @else
                                <div class="macho-table macho-table-stacked">
                                    <table class="w-full">
                                        <thead>
                                            <tr><th>Subscriber</th><th>Username</th><th>Contact</th><th>Service</th><th>Status</th></tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($group['items'] as $subscriber)
                                                <tr>
                                                    <td data-label="Subscriber">
                                                        <a href="{{ route('subscribers.show', $subscriber) }}" class="macho-inline-link font-semibold">{{ $subscriber->name }}</a>
                                                        <div class="text-xs text-slate-500">{{ $subscriber->account_number }}</div>
                                                    </td>
                                                    <td data-label="Username">{{ $subscriber->username }}</td>
                                                    <td data-label="Contact">
                                                        {{ $subscriber->phone ?: ($subscriber->email ?: '—') }}
                                                        @if ($subscriber->phone && $subscriber->email)
                                                            <div class="text-xs text-slate-500">{{ $subscriber->email }}</div>
                                                        @endif
                                                    </td>
                                                    <td data-label="Service">
                                                        {{ $typeLabel($subscriber->type) }}
                                                        @if ($subscriber->package)
                                                            <div class="text-xs text-slate-500">{{ $subscriber->package->name }}{{ $subscriber->package->trashed() ? ' (archived)' : '' }}</div>
                                                        @endif
                                                    </td>
                                                    <td data-label="Status">
                                                        @php
                                                            $state = $subscriber->status->value;
                                                            if ($state === 'active' && $subscriber->isExpired()) {
                                                                $state = 'expired';
                                                            } elseif ($state === 'active' && $subscriber->isInGrace()) {
                                                                $state = 'grace';
                                                            }
                                                            $tone = ['active' => 'active', 'grace' => 'warning', 'expired' => 'warning', 'blocked' => 'failed'][$state] ?? 'unknown';
                                                        @endphp
                                                        <x-ui.status-badge :status="$tone">{{ $state === 'grace' ? 'In grace' : ucfirst($state) }}</x-ui.status-badge>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                @if ($group['more'])
                                    <a href="{{ route('subscribers.index', ['q' => $term]) }}" class="macho-inline-link mt-4 inline-block text-sm">See all matching subscribers</a>
                                @endif
                            @endif
                        </x-ui.table-shell>
                    @endisset

                    @isset($results['payments'])
                        @php $group = $results['payments']; @endphp
                        <x-ui.table-shell data-search-group="payments" title="Payments" :subtitle="$summary($group, 'payments').' · Times shown in '.$timezone">
                            @if ($group['items']->isEmpty())
                                <p class="text-sm text-slate-500">No payments match this search.</p>
                            @else
                                <div class="macho-table macho-table-stacked">
                                    <table class="w-full">
                                        <thead>
                                            <tr><th>Payment</th><th>Subscriber</th><th>Amount</th><th>Method</th><th>Status</th><th>Created</th></tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($group['items'] as $payment)
                                                <tr>
                                                    <td data-label="Payment">
                                                        <a href="{{ route('payments.show', $payment) }}" class="macho-inline-link font-semibold">{{ $payment->receipt_number ?? '#'.$payment->id }}</a>
                                                        <div class="font-mono text-xs text-slate-500">{{ \Illuminate\Support\Str::limit($payment->reference, 8, '') }}</div>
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
                                                    <td data-label="Status" class="whitespace-nowrap">
                                                        <x-ui.status-badge :status="$payment->status->value === 'confirmed' ? 'success' : $payment->status->value">{{ ucfirst($payment->status->value) }}</x-ui.status-badge>
                                                        @if ($payment->isSimulated())
                                                            <x-ui.status-badge status="unknown">Simulated</x-ui.status-badge>
                                                        @endif
                                                    </td>
                                                    <td data-label="Created" class="whitespace-nowrap">{{ $payment->created_at?->copy()->setTimezone($timezone)->format('j M Y, H:i') }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                @if ($group['more'])
                                    <a href="{{ route('payments.index', ['q' => $term]) }}" class="macho-inline-link mt-4 inline-block text-sm">See all matching payments</a>
                                @endif
                            @endif
                        </x-ui.table-shell>
                    @endisset

                    @isset($results['routers'])
                        @php $group = $results['routers']; @endphp
                        <x-ui.table-shell data-search-group="routers" title="Routers" :subtitle="$summary($group, 'routers')">
                            @if ($group['items']->isEmpty())
                                <p class="text-sm text-slate-500">No routers match this search.</p>
                            @else
                                <div class="macho-table macho-table-stacked">
                                    <table class="w-full">
                                        <thead>
                                            <tr><th>Router</th><th>Site</th><th>Identity</th><th>Status</th></tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($group['items'] as $router)
                                                <tr>
                                                    <td data-label="Router">
                                                        <a href="{{ route('routers.show', $router) }}" class="macho-inline-link font-semibold">{{ $router->name }}</a>
                                                        <div class="text-xs text-slate-500">{{ $router->host }}</div>
                                                    </td>
                                                    <td data-label="Site">{{ $router->site?->name ?? '—' }}</td>
                                                    <td data-label="Identity">
                                                        {{ $router->router_identity ?: 'Unknown' }}
                                                        @if ($router->routeros_version)
                                                            <div class="text-xs text-slate-500">RouterOS {{ $router->routeros_version }}</div>
                                                        @endif
                                                    </td>
                                                    <td data-label="Status">
                                                        @php $state = $router->routerConnection?->status?->value; @endphp
                                                        <x-ui.status-badge :status="in_array($state, ['pending', 'connecting'], true) ? 'pending' : ($state ?? 'unknown')">{{ match ($state) { null => 'Not connected', 'pending' => 'Awaiting setup', default => ucfirst($state) } }}</x-ui.status-badge>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                @if ($group['more'])
                                    <p class="mt-4 text-sm text-slate-500">More routers match. Refine the search or <a href="{{ route('routers.index') }}" class="macho-inline-link">open the router list</a>.</p>
                                @endif
                            @endif
                        </x-ui.table-shell>
                    @endisset
                @endif
            @endif
        </div>
    </div>
</x-app-layout>
