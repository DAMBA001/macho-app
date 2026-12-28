@php
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : (string) $value));
    $typeLabel = fn ($type) => match ($type) { \App\Enums\SubscriberType::Pppoe => 'PPPoE', \App\Enums\SubscriberType::Binding => 'IP/MAC binding', default => ucfirst($type->value) };
    $enum = fn (array $cases, ?callable $text = null) => collect($cases)->mapWithKeys(fn ($case) => [$case->value => ($text ?? $label)($case)])->all();
    $providerLabel = fn (string $provider) => match ($provider) {
        'manual' => 'Manual',
        'iotec' => 'iOtec (sandbox)',
        'simulator' => 'Simulator',
        default => ucfirst($provider),
    };
    $value = fn (string $export, string $name, string $default = '') => $failed === $export ? (string) ($old[$name] ?? '') : $default;
    $typeOptions = $enum($types, $typeLabel);
    $routerOptions = $routers->pluck('name', 'id')->all();
    $subscriberOptions = $subscribers->mapWithKeys(fn ($subscriber) => [$subscriber->id => $subscriber->name.' ('.$subscriber->account_number.')'])->all();
    $grid = 'grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end';
    $input = 'mt-1 block w-full text-sm';
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Reports</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Exports</h2>
            <p class="mt-2 text-sm">Download CSV files of up to {{ number_format($maxRows) }} rows. Dates and times use {{ $timezone }}.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (! in_array(true, $allowed, true))
                <x-ui.card>
                    <x-ui.empty-state label="Exports" title="No exports available" message="Your role cannot export subscribers, payments or sessions." />
                </x-ui.card>
            @endif

            @if ($allowed['subscribers'])
                @php $export = 'subscribers'; @endphp
                <x-ui.card id="export-subscribers" title="Subscribers" subtitle="Customer details, service and expiry. Access passwords are never included.">
                    @include('exchange.partials.errors')
                    <form method="GET" action="{{ route('exports.subscribers') }}" class="{{ $grid }}">
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-input-label for="subscribers-q" value="Search" />
                            <x-text-input id="subscribers-q" name="q" type="search" maxlength="100" :class="$input" :value="$value($export, 'q')" placeholder="Name, username, account, phone, email, IP or MAC" />
                        </div>
                        @include('exchange.partials.select', ['name' => 'type', 'title' => 'Type', 'all' => 'All types', 'options' => $typeOptions, 'current' => $value($export, 'type')])
                        @include('exchange.partials.select', ['name' => 'status', 'title' => 'Status', 'all' => 'All statuses', 'options' => $enum($subscriberStatuses), 'current' => $value($export, 'status')])
                        @include('exchange.partials.select', ['name' => 'package_id', 'title' => 'Package', 'all' => 'All packages', 'options' => $packages->mapWithKeys(fn ($package) => [$package->id => $package->name.($package->trashed() ? ' (archived)' : '')])->all(), 'current' => $value($export, 'package_id')])
                        @include('exchange.partials.select', ['name' => 'mikrotik_device_id', 'title' => 'Router', 'all' => 'All routers', 'options' => $routerOptions, 'current' => $value($export, 'mikrotik_device_id')])
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-primary-button>Download subscribers CSV</x-primary-button>
                        </div>
                    </form>
                </x-ui.card>
            @endif

            @if ($allowed['payments'])
                @php $export = 'payments'; @endphp
                <x-ui.card id="export-payments" title="Payments" subtitle="One row per payment. The date range uses the day each payment was created.">
                    @include('exchange.partials.errors')
                    <form method="GET" action="{{ route('exports.payments') }}" class="{{ $grid }}">
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-input-label for="payments-q" value="Search" />
                            <x-text-input id="payments-q" name="q" type="search" maxlength="100" :class="$input" :value="$value($export, 'q')" placeholder="Reference, receipt, account number, name or phone" />
                        </div>
                        @include('exchange.partials.select', ['name' => 'status', 'title' => 'Status', 'all' => 'All statuses', 'options' => $enum($paymentStatuses), 'current' => $value($export, 'status')])
                        @include('exchange.partials.select', ['name' => 'method', 'title' => 'Method', 'all' => 'All methods', 'options' => $enum($methods), 'current' => $value($export, 'method')])
                        @include('exchange.partials.select', ['name' => 'purpose', 'title' => 'Purpose', 'all' => 'All purposes', 'options' => $enum($purposes), 'current' => $value($export, 'purpose')])
                        @include('exchange.partials.select', ['name' => 'provider', 'title' => 'Source', 'all' => 'All sources', 'options' => collect($providers)->mapWithKeys(fn ($provider) => [$provider => $providerLabel($provider)])->all(), 'current' => $value($export, 'provider')])
                        <div class="sm:col-span-2">
                            @include('exchange.partials.select', ['name' => 'subscriber_id', 'title' => 'Subscriber', 'all' => 'All subscribers', 'options' => $subscriberOptions, 'current' => $value($export, 'subscriber_id')])
                        </div>
                        <div>
                            <x-input-label for="payments-from" value="From" />
                            <x-text-input id="payments-from" name="from" type="date" :class="$input" :value="$value($export, 'from')" />
                        </div>
                        <div>
                            <x-input-label for="payments-to" value="To" />
                            <x-text-input id="payments-to" name="to" type="date" :class="$input" :value="$value($export, 'to')" />
                        </div>
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-primary-button>Download payments CSV</x-primary-button>
                        </div>
                    </form>
                </x-ui.card>
            @endif

            @if ($allowed['sessions'])
                @php $export = 'sessions'; @endphp
                <x-ui.card id="export-sessions" title="Sessions" :subtitle="'Online and ended sessions that started in the chosen range, up to '.$maxSessionDays.' days.'">
                    @include('exchange.partials.errors')
                    <form method="GET" action="{{ route('exports.sessions') }}" class="{{ $grid }}">
                        <div>
                            <x-input-label for="sessions-from" value="From" />
                            <x-text-input id="sessions-from" name="from" type="date" required :class="$input" :value="$value($export, 'from', $sessionRange['from']) ?: $sessionRange['from']" />
                        </div>
                        <div>
                            <x-input-label for="sessions-to" value="To" />
                            <x-text-input id="sessions-to" name="to" type="date" required :class="$input" :value="$value($export, 'to', $sessionRange['to']) ?: $sessionRange['to']" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label for="sessions-q" value="Search" />
                            <x-text-input id="sessions-q" name="q" type="search" maxlength="100" :class="$input" :value="$value($export, 'q')" placeholder="Username, IP, MAC, name or account number" />
                        </div>
                        @include('exchange.partials.select', ['name' => 'type', 'title' => 'Type', 'all' => 'All types', 'options' => $typeOptions, 'current' => $value($export, 'type')])
                        @include('exchange.partials.select', ['name' => 'mikrotik_device_id', 'title' => 'Router', 'all' => 'All routers', 'options' => $routerOptions, 'current' => $value($export, 'mikrotik_device_id')])
                        <div class="sm:col-span-2">
                            @include('exchange.partials.select', ['name' => 'subscriber_id', 'title' => 'Subscriber', 'all' => 'All subscribers', 'options' => $subscriberOptions, 'current' => $value($export, 'subscriber_id')])
                        </div>
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-primary-button>Download sessions CSV</x-primary-button>
                        </div>
                    </form>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
