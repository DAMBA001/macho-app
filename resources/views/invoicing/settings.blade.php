@php
    $text = fn ($value, $default) => is_scalar($value) ? (string) $value : (string) $default;
    $recurring = (bool) old('recurring_enabled', $values['recurring_enabled']);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Billing</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Invoice settings</h2>
                <p class="mt-2 text-sm">Changes apply to invoices issued from now on.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('invoices.index') }}" class="macho-dark-action">All invoices</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('invoicing.partials.flash')

            <form method="POST" action="{{ route('invoices.settings.update') }}" class="space-y-6">
                @csrf
                @method('PUT')

                <x-ui.card title="Numbering and tax">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="prefix" value="Invoice number prefix" />
                            <x-text-input id="prefix" name="prefix" type="text" maxlength="12" required class="mt-1 block w-full" :value="$text(old('prefix'), $values['prefix'])" />
                            <p class="macho-form-help">For example {{ $values['prefix'] }}000001.</p>
                            <x-input-error :messages="$errors->get('prefix')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="tax_rate" value="Tax rate (%)" />
                            <x-text-input id="tax_rate" name="tax_rate" type="text" inputmode="decimal" maxlength="6" required class="mt-1 block w-full" :value="$text(old('tax_rate'), $taxRate)" />
                            <p class="macho-form-help">Added on top of each invoice subtotal. Use 0 for no tax.</p>
                            <x-input-error :messages="$errors->get('tax_rate')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="due_days" value="Days until due" />
                            <x-text-input id="due_days" name="due_days" type="number" min="0" :max="config('invoicing.max_due_days')" required class="mt-1 block w-full" :value="$text(old('due_days'), $values['due_days'])" />
                            <x-input-error :messages="$errors->get('due_days')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card title="Recurring renewal invoices" subtitle="Active PPPoE subscribers with a priced package on sale get one renewal invoice before their service ends.">
                    <div class="space-y-4">
                        <input type="hidden" name="recurring_enabled" value="0">
                        <label class="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="recurring_enabled" value="1" class="rounded border-slate-300" @checked($recurring)>
                            Issue renewal invoices automatically
                        </label>
                        <div class="sm:max-w-xs">
                            <x-input-label for="recurring_lead_days" value="Days before expiry" />
                            <x-text-input id="recurring_lead_days" name="recurring_lead_days" type="number" min="1" :max="config('invoicing.max_lead_days')" required class="mt-1 block w-full" :value="$text(old('recurring_lead_days'), $values['recurring_lead_days'])" />
                            <x-input-error :messages="$errors->get('recurring_lead_days')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <div class="flex justify-end">
                    <x-primary-button>Save settings</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
