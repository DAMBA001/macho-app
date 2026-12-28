@php
    $day = fn ($date) => $date?->setTimezone($timezone)->format('j M Y');
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i');
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : $value));
    $rate = \App\Services\Invoicing\InvoicingSettings::percent($invoice->tax_rate_bps);
    $facts = array_filter([
        'Issued' => $day($invoice->issued_at),
        'Due' => $day($invoice->due_at),
        'Package' => $invoice->package ? $invoice->package->name.($invoice->package->trashed() ? ' (archived)' : '') : null,
        'Service period' => $invoice->period_start && $invoice->period_end ? $day($invoice->period_start).' – '.$day($invoice->period_end) : null,
        'Paid' => $day($invoice->paid_at),
        'Cancelled' => $day($invoice->cancelled_at),
    ]);
    $rows = $invoice->items->map(fn ($item) => [
        'description' => $item->description,
        'quantity' => $item->quantity,
        'unit' => $item->unitPrice($invoice->currency),
        'total' => $item->total($invoice->currency),
    ])->all();
    $totals = [
        'Subtotal' => [$invoice->subtotal(), false],
        'Tax ('.$rate.'%)' => [$invoice->tax(), false],
        'Total' => [$invoice->total(), true],
        'Paid' => [$invoice->paid(), false],
    ];
    if ($invoice->isOpen()) {
        $totals['Balance due'] = [$invoice->balance(), true];
    }
    if (! $invoice->overpaid()->isZero()) {
        $totals['Overpaid'] = [$invoice->overpaid(), true];
    }
    $text = fn ($value, string $default = '') => is_scalar($value) ? (string) $value : $default;
    $phone = $invoice->subscriber && ! $invoice->subscriber->trashed() ? (string) $invoice->subscriber->phone : '';
    $method = $text(old('method'), $phone !== '' ? 'mobile_money' : 'cash');
    $hasActions = ($invoice->isOpen() && auth()->user()->can('payments.create'))
        || ($invoice->canBeCancelled() && auth()->user()->can('invoices.manage'));
    $noticeLabels = [
        'invoice.late_payment' => 'A payment arrived after this invoice was closed. Review it with the subscriber.',
        'invoice.overpaid' => 'This invoice was overpaid.',
        'invoice.renewal_skipped' => 'Service was not renewed.',
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">{{ $invoice->number }}</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $invoice->total()->format() }}</h2>
                <p class="mt-2 text-sm">{{ $invoice->renews_service ? 'Renewal invoice' : 'Itemized invoice' }} · due {{ $day($invoice->due_at) }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('invoices.index') }}" class="macho-dark-action">All invoices</a>
                <a href="{{ route('invoices.pdf', $invoice) }}" class="macho-primary-action">Download PDF</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('invoicing.partials.flash')

            @foreach ($notices as $notice)
                <x-ui.alert-banner tone="warning">
                    {{ $noticeLabels[$notice->action] }}
                    @if (is_string($notice->context['reason'] ?? null)) {{ $notice->context['reason'] }} @endif
                    <span class="text-xs">({{ $when($notice->created_at) }})</span>
                </x-ui.alert-banner>
            @endforeach

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div @class(['min-w-0 space-y-6', 'lg:col-span-2' => $hasActions, 'lg:col-span-3' => ! $hasActions])>
                    <x-ui.card>
                        <div class="mb-4 flex flex-wrap items-center gap-3">
                            @include('invoicing.partials.status')
                            @if ($invoice->renews_service && $invoice->isOpen())
                                <span class="text-sm text-slate-500">Paying this invoice in full renews the subscriber's service.</span>
                            @endif
                        </div>
                        @include('invoicing.partials.document', [
                            'number' => $invoice->number,
                            'subscriber' => $invoice->subscriber,
                            'facts' => $facts,
                            'rows' => $rows,
                            'totals' => $totals,
                            'notes' => $invoice->notes,
                        ])
                    </x-ui.card>

                    @can('payments.view')
                        <x-ui.table-shell title="Payments" :subtitle="'Times shown in '.$timezone">
                            @if ($payments->isEmpty())
                                <x-ui.empty-state label="Payments" title="No payments yet" message="Payments made against this invoice will appear here." />
                            @else
                                <div class="macho-table macho-table-stacked">
                                    <table class="w-full">
                                        <thead>
                                            <tr>
                                                <th>Payment</th>
                                                <th>When</th>
                                                <th class="text-right">Amount</th>
                                                <th>Status</th>
                                                <th class="text-right">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($payments as $payment)
                                                <tr>
                                                    <td data-label="Payment">
                                                        <a href="{{ route('payments.show', $payment) }}" class="macho-inline-link">{{ $payment->receipt_number ?? 'Payment #'.$payment->id }}</a>
                                                        <div class="text-xs text-slate-500">{{ $label($payment->method) }}{{ $payment->isSimulated() ? ' · simulated' : '' }}</div>
                                                    </td>
                                                    <td data-label="When" class="whitespace-nowrap">{{ $when($payment->confirmed_at ?? $payment->created_at) }}</td>
                                                    <td data-label="Amount" class="whitespace-nowrap text-right">{{ $payment->amount()->format() }}</td>
                                                    <td data-label="Status">
                                                        <x-ui.status-badge :status="match ($payment->status->value) { 'confirmed' => 'success', 'pending' => 'pending', 'failed' => 'failed', default => 'unknown' }">{{ $label($payment->status) }}</x-ui.status-badge>
                                                    </td>
                                                    <td data-label="Action" class="text-right">
                                                        @if ($payment->status === \App\Enums\PaymentStatus::Confirmed)
                                                            <a href="{{ route('receipts.show', $payment) }}" class="macho-inline-link text-sm">Receipt</a>
                                                        @elseif ($payment->isPending() && ! $payment->isManual() && auth()->user()->can('payments.create'))
                                                            <form method="POST" action="{{ route('invoices.payments.refresh', [$invoice, $payment]) }}">
                                                                @csrf
                                                                <button type="submit" class="macho-inline-link text-sm">Check status</button>
                                                            </form>
                                                        @else
                                                            <span class="text-slate-400">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </x-ui.table-shell>
                    @endcan
                </div>

                @if ($hasActions)
                <div class="min-w-0 space-y-6">
                    @if ($invoice->isOpen())
                        @can('payments.create')
                            <x-ui.card title="Take payment" :subtitle="'Balance due '.$invoice->balance()->format()">
                                @if ($payments->contains(fn ($p) => $p->isPending()))
                                    <x-ui.alert-banner tone="warning" class="mb-4">A payment prompt for this invoice is still waiting for approval.</x-ui.alert-banner>
                                @endif
                                <form method="POST" action="{{ route('invoices.payments.store', $invoice) }}" class="space-y-4"
                                    x-data="{ method: @js($method), amount: @js($text(old('amount'), $invoice->balance()->toDecimal())), sending: false, get mobile() { return this.method === 'mobile_money'; } }"
                                    @submit="sending = true">
                                    @csrf
                                    <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
                                    <div>
                                        <x-input-label for="method" value="Method" />
                                        <select id="method" name="method" class="mt-1 block w-full" x-model="method" required>
                                            <option value="mobile_money" @selected($method === 'mobile_money')>Mobile money prompt</option>
                                            <option value="cash" @selected($method === 'cash')>Cash</option>
                                            <option value="bank" @selected($method === 'bank')>Bank</option>
                                        </select>
                                        <x-input-error :messages="$errors->get('method')" class="mt-2" />
                                    </div>
                                    <div>
                                        <x-input-label for="amount" :value="'Amount ('.$invoice->currency.')'" />
                                        <x-text-input id="amount" name="amount" type="text" inputmode="decimal" maxlength="24" required class="mt-1 block w-full"
                                            :value="$text(old('amount'), $invoice->balance()->toDecimal())" x-model="amount" />
                                        <p class="macho-form-help">Enter less than the balance for a partial payment.
                                            <button type="button" class="macho-inline-link" @click="amount = @js($invoice->balance()->toDecimal())">Use full balance</button>
                                        </p>
                                        <x-input-error :messages="$errors->get('amount')" class="mt-2" />
                                    </div>
                                    <div x-show="mobile">
                                        <x-input-label for="payer_phone" value="Payer phone" />
                                        <x-text-input id="payer_phone" name="payer_phone" type="tel" maxlength="32" class="mt-1 block w-full"
                                            :value="$text(old('payer_phone'), $phone)" x-bind:required="mobile" x-bind:disabled="! mobile" />
                                        <p class="macho-form-help">The payment prompt goes to this number.</p>
                                        <x-input-error :messages="$errors->get('payer_phone')" class="mt-2" />
                                    </div>
                                    <div x-show="! mobile" @if ($method === 'mobile_money') style="display: none" @endif>
                                        <x-input-label for="receipt_number" value="Receipt or bank reference" />
                                        <x-text-input id="receipt_number" name="receipt_number" type="text" maxlength="64" class="mt-1 block w-full"
                                            :value="$text(old('receipt_number'))" x-bind:disabled="mobile" />
                                        <p class="macho-form-help">Leave blank to generate a receipt number.</p>
                                        <x-input-error :messages="$errors->get('receipt_number')" class="mt-2" />
                                    </div>
                                    <x-primary-button x-bind:disabled="sending">
                                        <span x-text="mobile ? 'Send payment prompt' : 'Record payment'">Take payment</span>
                                    </x-primary-button>
                                </form>
                            </x-ui.card>
                        @endcan
                    @endif

                    @if ($invoice->canBeCancelled())
                        @can('invoices.manage')
                            <x-ui.card title="Cancel invoice" subtitle="The invoice stays on record and can no longer be paid." x-data="{ confirming: false }">
                                <button type="button" x-show="! confirming" @click="confirming = true" class="macho-danger-action">Cancel invoice</button>
                                <form method="POST" action="{{ route('invoices.cancel', $invoice) }}" x-show="confirming" style="display: none" class="space-y-3">
                                    @csrf
                                    <p class="text-sm font-semibold text-red-800">Cancel {{ $invoice->number }}? This cannot be undone.</p>
                                    <div class="flex flex-wrap gap-3">
                                        <x-danger-button>Yes, cancel invoice</x-danger-button>
                                        <x-secondary-button @click="confirming = false">Keep it</x-secondary-button>
                                    </div>
                                </form>
                            </x-ui.card>
                        @endcan
                    @endif
                </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
