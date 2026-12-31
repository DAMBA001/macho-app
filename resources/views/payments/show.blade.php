@php
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i:s');
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : $value));
    $provider = match ($payment->provider) {
        'manual' => 'Manual entry',
        'iotec' => 'iOtec (sandbox)',
        'simulator' => 'Simulator',
        default => ucfirst($payment->provider),
    };
    $details = [
        'Reference' => $payment->reference,
        'Receipt number' => $payment->receipt_number,
        'Source' => $provider,
        'Provider reference' => $payment->isManual() ? null : $payment->provider_reference,
        'Method' => $label($payment->method),
        'Purpose' => $label($payment->purpose),
        'Package' => $payment->package ? $payment->package->name.($payment->package->trashed() ? ' (archived)' : '') : null,
        'Invoice' => $payment->invoice?->number,
        'Payer phone' => $payment->payer_phone,
        'Payer reference' => $payment->payer_reference,
        'Router' => $payment->router?->name,
        'Channel' => $label($payment->channel),
        'Recorded by' => $payment->recorder?->name ?? 'System',
        'Renews service' => $payment->renews_service ? 'Yes' : 'No',
        'Created' => $when($payment->created_at),
        'Confirmed' => $when($payment->confirmed_at),
        'Applied' => $when($payment->applied_at),
        'Reversed' => $when($payment->reversed_at),
        'Last checked' => $when($payment->last_checked_at),
        'Note' => is_string($payment->metadata['note'] ?? null) ? $payment->metadata['note'] : null,
    ];
    $eventLabels = [
        'created' => 'Payment created',
        'gateway_accepted' => 'Gateway accepted the request',
        'gateway_error' => 'Gateway error',
        'status_checked' => 'Status checked with the gateway',
        'poll_failed' => 'Automatic status check failed',
        'callback_received' => 'Callback received',
        'callback_verified' => 'Callback verified',
        'callback_rejected' => 'Callback rejected',
        'callback_deferred' => 'Callback deferred',
        'callback_processed' => 'Callback processed',
        'confirmed' => 'Payment confirmed and posted to the ledger',
        'late_confirmation' => 'Confirmed after an earlier failure',
        'renewed' => 'Subscriber service renewed',
        'renewal_skipped' => 'Service was not renewed',
        'invoice_applied' => 'Applied to the invoice',
        'invoice_deferred' => 'Waiting for invoicing to apply this payment',
        'failed' => 'Payment failed',
        'cancelled' => 'Payment cancelled',
        'result_rejected' => 'Gateway result rejected',
        'result_ignored' => 'Gateway result ignored',
        'matched' => 'Matched to a subscriber',
        'reversed' => 'Payment reversed',
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">{{ $payment->receipt_number ?? 'Payment #'.$payment->id }}</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $payment->amount()->format() }}</h2>
                <p class="mt-2 text-sm">{{ $label($payment->method) }} · {{ $label($payment->purpose) }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('payments.index') }}" class="macho-dark-action">All payments</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('payments.partials.flash')

            @if ($payment->isSimulated())
                <x-ui.alert-banner tone="warning" data-simulator-notice>This is a simulated payment. No real money moved.</x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="min-w-0 space-y-6 lg:col-span-2"
                    @if ($payment->isPending())
                        x-data="{
                            async refresh() {
                                if (document.hidden) return;
                                try {
                                    const response = await fetch(window.location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                                    if (! response.ok || response.redirected) return;
                                    const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-payment-live]');
                                    if (! next) return;
                                    if (next.dataset.paymentLive !== 'pending') { window.location.reload(); return; }
                                    this.$el.innerHTML = next.innerHTML;
                                } catch (e) {}
                            },
                        }"
                        x-init="setInterval(() => refresh(), {{ $refreshSeconds * 1000 }})"
                    @endif
                    data-payment-live="{{ $payment->status->value }}">
                    <x-ui.card title="Details" :subtitle="'Times shown in '.$timezone">
                        <div class="mb-4">@include('payments.partials.status')</div>

                        @if ($payment->failure_reason)
                            <x-ui.alert-banner tone="danger" class="mb-4">{{ $payment->failure_reason }}</x-ui.alert-banner>
                        @endif
                        @if ($payment->metadata['reversal_reason'] ?? null)
                            <x-ui.alert-banner tone="warning" class="mb-4">Reversed: {{ $payment->metadata['reversal_reason'] }}</x-ui.alert-banner>
                        @endif
                        @if ($payment->status === \App\Enums\PaymentStatus::Confirmed && $payment->renews_service && $payment->applied_at === null)
                            <x-ui.alert-banner tone="warning" class="mb-4">This payment was received but has not renewed service.</x-ui.alert-banner>
                        @endif

                        <dl class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Subscriber</dt>
                                <dd class="mt-1 text-sm text-slate-900 break-words">
                                    @if ($payment->subscriber)
                                        @if (! $payment->subscriber->trashed() && auth()->user()->can('subscribers.view'))
                                            <a href="{{ route('subscribers.show', $payment->subscriber) }}" class="macho-inline-link">{{ $payment->subscriber->name }}</a>
                                        @else
                                            {{ $payment->subscriber->name }}{{ $payment->subscriber->trashed() ? ' (deleted)' : '' }}
                                        @endif
                                        <span class="text-slate-500">· {{ $payment->subscriber->account_number }}</span>
                                    @else
                                        Unmatched
                                    @endif
                                </dd>
                            </div>
                            @foreach ($details as $name => $detail)
                                @continue(blank($detail))
                                <div>
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $name }}</dt>
                                    <dd class="mt-1 text-sm text-slate-900 break-words">
                                        @if ($name === 'Invoice' && auth()->user()?->can('invoices.view'))
                                            <a href="{{ route('invoices.show', $payment->invoice) }}" class="macho-inline-link">{{ $detail }}</a>
                                        @else
                                            {{ $detail }}
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    </x-ui.card>

                    <x-ui.table-shell title="Ledger entries">
                        @if ($ledger->isEmpty())
                            <p class="text-sm text-slate-500">Nothing has been posted to the ledger for this payment.</p>
                        @else
                            <ul class="divide-y divide-slate-100">
                                @foreach ($ledger as $entry)
                                    <li class="flex flex-col gap-1 py-3 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                                        <div class="min-w-0">
                                            <p class="text-sm font-semibold text-slate-900">{{ $label($entry->type) }}</p>
                                            <p class="text-sm text-slate-600 break-words">{{ $entry->description }}</p>
                                            <p class="text-xs text-slate-500">{{ $when($entry->occurred_at) }} · {{ $entry->user?->name ?? 'System' }}</p>
                                        </div>
                                        <p class="whitespace-nowrap text-sm font-semibold text-slate-900">{{ $entry->amount()->format() }}</p>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </x-ui.table-shell>

                    <x-ui.card title="History">
                        @if ($events->isEmpty())
                            <p class="text-sm text-slate-500">No history recorded.</p>
                        @else
                            <ol class="space-y-3">
                                @foreach ($events as $event)
                                    <li class="border-l-2 border-slate-200 pl-3">
                                        <p class="text-sm font-semibold text-slate-900">{{ $eventLabels[$event->type] ?? $label($event->type) }}</p>
                                        <p class="text-xs text-slate-500">
                                            {{ $when($event->created_at) }}
                                            @if (is_string($event->payload['reason'] ?? null))
                                                · {{ $event->payload['reason'] }}
                                            @elseif ($event->type === 'callback_processed' && ($event->payload['changed'] ?? true) === false)
                                                · no change
                                            @elseif (is_string($event->payload['status'] ?? null))
                                                · {{ $event->payload['status'] }}
                                            @endif
                                        </p>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </x-ui.card>
                </div>

                <div class="min-w-0 space-y-6">
                    @if ($payment->isPending() && ! $payment->isManual())
                        <x-ui.card title="Waiting for payment" :subtitle="'This page checks for updates every '.$refreshSeconds.' seconds.'">
                            @if ($payment->checkout_url)
                                <a href="{{ $payment->checkout_url }}" class="macho-inline-link text-sm" target="_blank" rel="noopener noreferrer">Open checkout</a>
                            @endif
                            @can('payments.create')
                                <form method="POST" action="{{ route('payments.refresh', $payment) }}">
                                    @csrf
                                    <x-primary-button>Check status now</x-primary-button>
                                </form>
                            @else
                                <p class="text-sm text-slate-500">The status updates automatically.</p>
                            @endcan
                        </x-ui.card>
                    @endif

                    @if ($payment->status === \App\Enums\PaymentStatus::Confirmed && \Illuminate\Support\Facades\Route::has('receipts.show'))
                        <x-ui.card title="Receipt">
                            <a href="{{ route('receipts.show', $payment) }}" class="macho-secondary-action">View receipt</a>
                        </x-ui.card>
                    @endif

                    @if ($payment->status === \App\Enums\PaymentStatus::Confirmed)
                        @can('payments.reverse')
                            <x-ui.card title="Reverse payment" subtitle="Adds an opposite ledger entry. The original entry stays on record.">
                                <form method="POST" action="{{ route('payments.reverse', $payment) }}" class="space-y-4">
                                    @csrf
                                    <div>
                                        <x-input-label for="reason" value="Reason" />
                                        <textarea id="reason" name="reason" rows="3" maxlength="255" required class="mt-1 block w-full">{{ old('reason') }}</textarea>
                                        <x-input-error :messages="$errors->get('reason')" class="mt-2" />
                                    </div>
                                    <x-danger-button>Reverse payment</x-danger-button>
                                </form>
                            </x-ui.card>
                        @endcan
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
