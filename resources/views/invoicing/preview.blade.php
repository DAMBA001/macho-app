@php
    $timezone = $brand['timezone'];
    $rate = \App\Services\Invoicing\InvoicingSettings::percent($totals['tax_rate_bps']);
    $rows = array_map(fn ($line) => [
        'description' => $line->description,
        'quantity' => $line->quantity,
        'unit' => $line->unitPrice,
        'total' => $line->unitPrice->multiply($line->quantity),
    ], $draft['lines']);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Billing</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Preview invoice</h2>
            <p class="mt-2 text-sm">Nothing has been issued yet. Check the details, then issue the invoice.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <x-ui.card>
                @include('invoicing.partials.document', [
                    'number' => 'Draft',
                    'subscriber' => $draft['subscriber'],
                    'facts' => [
                        'Issued' => now($timezone)->format('j M Y'),
                        'Due' => $draft['due_at']->setTimezone($timezone)->format('j M Y'),
                    ],
                    'rows' => $rows,
                    'totals' => [
                        'Subtotal' => [$totals['subtotal'], false],
                        'Tax ('.$rate.'%)' => [$totals['tax'], false],
                        'Total' => [$totals['total'], true],
                    ],
                    'notes' => $draft['notes'],
                ])
            </x-ui.card>

            <form method="POST" action="{{ route('invoices.store') }}" x-data="{ sending: false }"
                @submit="if (sending) { $event.preventDefault(); return; } sending = true"
                class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                @csrf
                <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
                <input type="hidden" name="tax_rate_bps" value="{{ $totals['tax_rate_bps'] }}">
                <input type="hidden" name="account_number" value="{{ $draft['subscriber']->account_number }}">
                <input type="hidden" name="due_date" value="{{ $draft['due_date'] }}">
                <textarea name="notes" hidden>{{ $draft['notes'] }}</textarea>
                @foreach ($draft['lines'] as $index => $line)
                    <input type="hidden" name="lines[{{ $index }}][description]" value="{{ $line->description }}">
                    <input type="hidden" name="lines[{{ $index }}][quantity]" value="{{ $line->quantity }}">
                    <input type="hidden" name="lines[{{ $index }}][unit_price]" value="{{ $line->unitPrice->toDecimal() }}">
                @endforeach

                <button type="submit" formaction="{{ route('invoices.draft') }}" class="macho-secondary-action">Edit draft</button>
                <x-primary-button>Issue invoice</x-primary-button>
            </form>
        </div>
    </div>
</x-app-layout>
