@php
    $text = fn ($value, string $default = '') => is_scalar($value) ? (string) $value : $default;
    $oldLines = collect(is_array(old('lines')) ? old('lines') : [])
        ->filter(fn ($line) => is_array($line))
        ->take($maxLines)
        ->values()
        ->map(fn (array $line, int $i) => [
            'key' => $i,
            'description' => $text($line['description'] ?? ''),
            'quantity' => $text($line['quantity'] ?? '1', '1'),
            'unit_price' => $text($line['unit_price'] ?? ''),
        ])->all();
    $state = [
        'number' => $text(old('account_number'), (string) ($selected?->account_number ?? '')),
        'subscribers' => $subscriberOptions,
        'lines' => $oldLines ?: [['key' => 0, 'description' => '', 'quantity' => '1', 'unit_price' => '']],
        'maxLines' => $maxLines,
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Billing</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">New invoice</h2>
            <p class="mt-2 text-sm">Add the charges, then review the invoice before issuing it.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('invoicing.partials.flash')

            <datalist id="subscriber-numbers">
                @foreach ($subscriberOptions as $option)
                    <option value="{{ $option['number'] }}">{{ $option['name'] }}</option>
                @endforeach
            </datalist>

            <form method="POST" action="{{ route('invoices.preview') }}" class="space-y-6"
                x-data="{
                    ...@js($state),
                    next: 1000,
                    get subscriber() {
                        const number = this.number.trim().toLowerCase();
                        return number ? this.subscribers.find((s) => s.number.toLowerCase() === number) ?? null : null;
                    },
                    add() {
                        if (this.lines.length < this.maxLines) this.lines.push({ key: this.next++, description: '', quantity: '1', unit_price: '' });
                    },
                    remove(key) {
                        if (this.lines.length > 1) this.lines = this.lines.filter((line) => line.key !== key);
                    },
                }">
                @csrf

                <x-ui.card title="Subscriber and due date">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="account_number" value="Subscriber account number" />
                            <x-text-input id="account_number" name="account_number" type="text" list="subscriber-numbers" class="mt-1 block w-full"
                                maxlength="32" autocomplete="off" required :value="$state['number']" x-model="number" />
                            <p class="macho-form-help" x-text="subscriber ? subscriber.name : (number ? 'This account number will be checked when you continue.' : 'Start typing a name or account number.')"></p>
                            <x-input-error :messages="$errors->get('account_number')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="due_date" value="Due date" />
                            <x-text-input id="due_date" name="due_date" type="date" class="mt-1 block w-full" required :min="$today"
                                :value="$text(old('due_date'), $defaultDue)" />
                            <x-input-error :messages="$errors->get('due_date')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card title="Line items" :subtitle="'Tax of '.$taxRate.'% is added on top of the subtotal.'">
                    <div class="space-y-4">
                        <template x-for="(line, index) in lines" :key="line.key">
                            <fieldset class="grid gap-3 border-b border-slate-100 pb-4 sm:grid-cols-12 sm:items-end">
                                <legend class="sr-only" x-text="'Line ' + (index + 1)"></legend>
                                <div class="sm:col-span-5">
                                    <label class="block text-sm font-medium text-slate-700" :for="'line-' + line.key + '-description'">Description</label>
                                    <input type="text" maxlength="255" required class="mt-1 block w-full rounded-md border-slate-300 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                                        :id="'line-' + line.key + '-description'" :name="'lines[' + index + '][description]'" x-model="line.description">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="block text-sm font-medium text-slate-700" :for="'line-' + line.key + '-quantity'">Quantity</label>
                                    <input type="number" min="1" max="{{ config('invoicing.max_quantity') }}" step="1" required class="mt-1 block w-full rounded-md border-slate-300 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                                        :id="'line-' + line.key + '-quantity'" :name="'lines[' + index + '][quantity]'" x-model="line.quantity">
                                </div>
                                <div class="sm:col-span-3">
                                    <label class="block text-sm font-medium text-slate-700" :for="'line-' + line.key + '-price'">Unit price ({{ $currency }})</label>
                                    <input type="text" inputmode="decimal" maxlength="24" required class="mt-1 block w-full rounded-md border-slate-300 shadow-sm focus:border-cyan-500 focus:ring-cyan-500"
                                        :id="'line-' + line.key + '-price'" :name="'lines[' + index + '][unit_price]'" x-model="line.unit_price">
                                </div>
                                <div class="sm:col-span-2">
                                    <button type="button" class="macho-secondary-action w-full justify-center disabled:opacity-40" @click="remove(line.key)" :disabled="lines.length === 1"
                                        :aria-label="'Remove line ' + (index + 1)">Remove</button>
                                </div>
                            </fieldset>
                        </template>
                        <x-secondary-button @click="add()" x-bind:disabled="lines.length >= maxLines">Add line</x-secondary-button>
                    </div>
                </x-ui.card>

                <x-ui.card title="Notes">
                    <x-input-label for="notes" value="Notes shown on the invoice" />
                    <textarea id="notes" name="notes" rows="3" maxlength="2000" class="mt-1 block w-full">{{ $text(old('notes')) }}</textarea>
                    <x-input-error :messages="$errors->get('notes')" class="mt-2" />
                    <p class="macho-form-help">Itemized invoices do not renew service. Use a renewal invoice below to bill the next package period.</p>
                </x-ui.card>

                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <a href="{{ route('invoices.index') }}" class="macho-inline-link text-sm">Cancel</a>
                    <x-primary-button>Preview invoice</x-primary-button>
                </div>
            </form>

            <x-ui.card title="Renewal invoice" subtitle="Bills the subscriber's current package. Paying it in full renews their service.">
                <form method="POST" action="{{ route('invoices.renewal') }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    @csrf
                    <div class="flex-1">
                        <x-input-label for="renewal_account_number" value="Subscriber account number" />
                        <x-text-input id="renewal_account_number" name="renewal_account_number" type="text" list="subscriber-numbers" class="mt-1 block w-full"
                            maxlength="32" autocomplete="off" required :value="$text(old('renewal_account_number'), (string) ($selected?->account_number ?? ''))" />
                    </div>
                    <button type="submit" class="macho-secondary-action">Issue renewal invoice</button>
                </form>
                <x-input-error :messages="$errors->get('renewal_account_number')" class="mt-2" />
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
