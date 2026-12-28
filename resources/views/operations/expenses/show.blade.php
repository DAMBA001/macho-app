@use('App\Services\Operations\OperationsWorkspace')
@php
    $facts = [
        'Date' => $expense->incurred_at->setTimezone($timezone)->format('j M Y'),
        'Category' => OperationsWorkspace::label('expenses.categories', $expense->category),
        'Payment method' => OperationsWorkspace::label('expenses.methods', $expense->method),
        'Reference' => $expense->reference ?: '—',
        'Site' => $expense->site?->name ?? '—',
        'Recorded by' => $expense->recorder?->name ?? '—',
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Expense</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $expense->amount()->format() }}</h2>
                <p class="mt-2 text-sm">{{ $expense->description }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('expenses.index') }}" class="macho-dark-action">All expenses</a>
                @can('expenses.manage')
                    <a href="{{ route('expenses.edit', $expense) }}" class="macho-primary-action">Edit expense</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('operations.partials.flash')

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <x-ui.card title="Details">
                    <dl class="grid gap-4 sm:grid-cols-2">
                        @foreach ($facts as $label => $value)
                            <div>
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                                <dd class="mt-1 break-words text-sm text-slate-900">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-ui.card>

                <x-ui.card title="Receipt">
                    @if ($expense->hasReceipt())
                        @if ($expense->receiptIsImage())
                            <a href="{{ route('expenses.receipt', $expense) }}" target="_blank" rel="noopener">
                                <img src="{{ route('expenses.receipt', $expense) }}" alt="Receipt for this expense" class="mb-4 max-h-96 rounded-xl border border-slate-200 object-contain" />
                            </a>
                        @endif
                        <p class="break-words text-sm text-slate-700">{{ $expense->receipt_name }} · {{ number_format(max(1, (int) ceil($expense->receipt_size / 1024))) }} KB</p>
                        <a href="{{ route('expenses.receipt', ['expense' => $expense, 'download' => 1]) }}" class="macho-secondary-action mt-4">Download receipt</a>
                    @else
                        <p class="text-sm text-slate-500">No receipt is attached to this expense.</p>
                        @can('expenses.manage')
                            <a href="{{ route('expenses.edit', $expense) }}" class="macho-inline-link mt-3 inline-block text-sm">Attach a receipt</a>
                        @endcan
                    @endif
                </x-ui.card>
            </div>

            @can('expenses.manage')
                <x-ui.delete-panel :action="route('expenses.destroy', $expense)" title="Delete expense"
                    message="Remove this expense and its receipt from the ledger. You may be asked to confirm your password." label="Delete expense" />
            @endcan
        </div>
    </div>
</x-app-layout>
