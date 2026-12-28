@php
    $statementErrors = $errors->getBag('statement');
    $statementValue = fn (string $field) => $statementErrors->any() && is_string($old = old($field)) ? $old : $statementPeriod[$field];
@endphp

<x-ui.card title="Statement" subtitle="Invoices, payments and ledger entries as a PDF">
    <form method="GET" action="{{ route('subscribers.statement', $subscriber) }}" class="space-y-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-1">
            <div>
                <x-input-label for="statement_from" value="From" />
                <x-text-input id="statement_from" name="from" type="date" class="mt-1 block w-full" :value="$statementValue('from')" required />
            </div>
            <div>
                <x-input-label for="statement_to" value="To" />
                <x-text-input id="statement_to" name="to" type="date" class="mt-1 block w-full" :value="$statementValue('to')" required />
            </div>
        </div>
        <x-input-error :messages="array_merge($statementErrors->get('from'), $statementErrors->get('to'))" />
        <x-primary-button>Download statement</x-primary-button>
    </form>
</x-ui.card>
