@php
    $editing = $expense->exists;
    $back = $editing ? route('expenses.show', $expense) : route('expenses.index');
    $exponent = \App\Support\Money::exponentFor($currency);
    $siteOptions = ['' => 'No site'] + $sites->pluck('name', 'id')->all();
    $limit = $maxKilobytes >= 1024 ? rtrim(rtrim(number_format($maxKilobytes / 1024, 1), '0'), '.').' MB' : $maxKilobytes.' KB';
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Expenses</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $editing ? 'Edit expense' : 'Add expense' }}</h2>
                <p class="mt-2 text-sm">{{ $editing ? $expense->description : 'Record a cost the business has paid.' }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ $back }}" class="macho-dark-action">{{ $editing ? 'Back to expense' : 'All expenses' }}</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <form method="POST" action="{{ $editing ? route('expenses.update', $expense) : route('expenses.store') }}" enctype="multipart/form-data"
              class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @csrf
            @if ($editing)
                @method('PUT')
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">Check the highlighted fields and try again.</x-ui.alert-banner>
            @endif

            <x-ui.card title="Expense">
                <div class="grid gap-5 sm:grid-cols-2">
                    @include('operations.partials.field', ['name' => 'description', 'label' => 'Description', 'required' => true, 'max' => 255, 'class' => 'sm:col-span-2', 'placeholder' => 'Monthly uplink from the carrier'])
                    @include('operations.partials.field', ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'options' => $categories, 'required' => true])
                    @include('operations.partials.field', ['name' => 'amount', 'label' => 'Amount ('.$currency.')', 'required' => true, 'max' => 24,
                        'inputmode' => $exponent > 0 ? 'decimal' : 'numeric', 'help' => $exponent > 0 ? "Up to {$exponent} decimal places." : 'Whole amounts only.'])
                    @include('operations.partials.field', ['name' => 'incurred_on', 'label' => 'Date', 'type' => 'date', 'required' => true])
                    @include('operations.partials.field', ['name' => 'method', 'label' => 'Payment method', 'type' => 'select', 'options' => $methods, 'required' => true])
                    @include('operations.partials.field', ['name' => 'reference', 'label' => 'Reference (optional)', 'max' => 128, 'placeholder' => 'Transaction or invoice number'])
                    @include('operations.partials.field', ['name' => 'site_id', 'label' => 'Site (optional)', 'type' => 'select', 'options' => $siteOptions])
                </div>
            </x-ui.card>

            <x-ui.card title="Receipt">
                @if ($expense->hasReceipt())
                    <p class="mb-3 text-sm text-slate-700">
                        Current receipt: <a href="{{ route('expenses.receipt', $expense) }}" class="macho-inline-link" target="_blank" rel="noopener">{{ $expense->receipt_name }}</a>
                    </p>
                @endif
                <x-input-label for="receipt" :value="$expense->hasReceipt() ? 'Replace receipt (optional)' : 'Upload receipt (optional)'" />
                <input id="receipt" name="receipt" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf"
                       class="mt-1 block w-full border p-2 text-sm" />
                <p class="macho-form-help">JPEG, PNG, WebP or PDF, up to {{ $limit }}. Only staff who can view expenses can open it.</p>
                <x-input-error :messages="$errors->get('receipt')" class="mt-2" />
                @if ($expense->hasReceipt())
                    <label class="mt-4 flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="remove_receipt" value="1" class="rounded border-slate-300" @checked(old('remove_receipt')) />
                        Remove the current receipt
                    </label>
                @endif
            </x-ui.card>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                <a href="{{ $back }}" class="macho-inline-link text-sm">Cancel</a>
                <x-primary-button>{{ $editing ? 'Save changes' : 'Record expense' }}</x-primary-button>
            </div>
        </form>
    </div>
</x-app-layout>
