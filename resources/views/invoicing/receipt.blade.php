@php
    $timezone = $brand['timezone'];
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : $value));
    $subscriber = $payment->subscriber;
    $canResend = $subscriber && ! $subscriber->trashed() && filled($subscriber->phone);
    $details = array_filter([
        'Received' => ($payment->confirmed_at ?? $payment->created_at)->setTimezone($timezone)->format('j M Y, H:i'),
        'Method' => $label($payment->method),
        'Purpose' => $label($payment->purpose),
        'Package' => $payment->package?->name,
        'Payer phone' => $payment->payer_phone,
        'Payment reference' => $payment->reference,
    ]);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Receipt</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $payment->amount()->format() }}</h2>
                <p class="mt-2 text-sm break-all">{{ $reference }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('payments.show', $payment) }}" class="macho-dark-action">View payment</a>
                <a href="{{ route('receipts.pdf', $payment) }}" class="macho-primary-action">Download PDF</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('invoicing.partials.flash')

            @if ($payment->isSimulated())
                <x-ui.alert-banner tone="warning">This is a simulated payment. No real money moved.</x-ui.alert-banner>
            @endif

            <x-ui.card>
                <div class="space-y-6">
                    @include('invoicing.partials.brand', ['title' => 'Receipt', 'number' => $reference])

                    <div>
                        <h4 class="text-xs font-bold uppercase tracking-wide text-slate-500">Received from</h4>
                        @if ($subscriber)
                            <p class="mt-1 font-bold text-slate-950 break-words">{{ $subscriber->name }}</p>
                            <p class="text-sm text-slate-600">Account {{ $subscriber->account_number }}</p>
                        @else
                            <p class="mt-1 text-sm text-slate-600">{{ $payment->payer_reference ?: ($payment->payer_phone ?: 'Customer') }}</p>
                        @endif
                    </div>

                    <dl class="grid gap-4 text-sm sm:grid-cols-2">
                        @foreach ($details as $name => $value)
                            <div class="min-w-0">
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $name }}</dt>
                                <dd class="mt-1 text-slate-900 break-words">{{ $value }}</dd>
                            </div>
                        @endforeach
                        @if ($payment->invoice)
                            <div>
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Invoice</dt>
                                <dd class="mt-1 text-slate-900">
                                    @can('invoices.view')
                                        <a href="{{ route('invoices.show', $payment->invoice) }}" class="macho-inline-link">{{ $payment->invoice->number }}</a>
                                    @else
                                        {{ $payment->invoice->number }}
                                    @endcan
                                </dd>
                            </div>
                        @endif
                    </dl>

                    <div class="flex justify-between gap-4 border-t border-slate-200 pt-4 text-lg font-black text-slate-950">
                        <span>Amount received</span>
                        <span class="whitespace-nowrap">{{ $payment->amount()->format() }}</span>
                    </div>
                </div>
            </x-ui.card>

            @can('messages.send')
                <x-ui.card title="Resend receipt" subtitle="Sends the payment received SMS to the subscriber again.">
                    @if ($canResend)
                        <form method="POST" action="{{ route('receipts.resend', $payment) }}" x-data="{ sending: false }" @submit="sending = true">
                            @csrf
                            <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
                            <x-primary-button x-bind:disabled="sending">Resend by SMS to {{ $subscriber->phone }}</x-primary-button>
                        </form>
                    @else
                        <p class="text-sm text-slate-500">This payment has no subscriber with a phone number to send the receipt to.</p>
                    @endif
                </x-ui.card>
            @endcan
        </div>
    </div>
</x-app-layout>
