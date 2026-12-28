@php
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value->value));
    $defaultMethod = $gateway === null ? 'cash' : 'mobile_money';
    $state = [
        'method' => (string) old('method', $defaultMethod),
        'purpose' => (string) old('purpose', 'renewal'),
        'number' => (string) old('account_number', $selected?->account_number ?? ''),
        'packageId' => (string) old('package_id', ''),
        'amount' => (string) old('amount', ''),
        'phone' => (string) old('payer_phone', $selected?->phone ?? ''),
        'renews' => (bool) old('renews_service', true),
        'subscribers' => $subscriberOptions,
        'packages' => $packageOptions,
        'fresh' => old('method') === null,
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Billing</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">New payment</h2>
            <p class="mt-2 text-sm">Send a mobile money prompt or record money received by cash or bank.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('payments.partials.gateway-notice')

            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <form method="POST" action="{{ route('payments.store') }}" class="space-y-6"
                x-data="{
                    ...@js($state),
                    sending: false,
                    get subscriber() {
                        const number = this.number.trim().toLowerCase();
                        return number ? this.subscribers.find((s) => s.number.toLowerCase() === number) ?? null : null;
                    },
                    get available() {
                        const s = this.subscriber;
                        if (! s) return this.packages;
                        return this.packages.filter((p) => p.types.includes(s.type) && (p.routers.length === 0 || p.routers.includes(s.router)));
                    },
                    get mobile() { return this.method === 'mobile_money'; },
                    get renewal() { return this.purpose === 'renewal'; },
                    pickSubscriber() {
                        const s = this.subscriber;
                        if (! s) return;
                        this.packageId = this.available.some((p) => p.id === s.packageId) ? s.packageId : '';
                        if (s.phone) this.phone = s.phone;
                        this.pickPackage();
                    },
                    pickPackage() {
                        const p = this.packages.find((p) => p.id === this.packageId);
                        if (p) this.amount = this.subscriber?.prices[p.id] ?? p.price;
                    },
                }"
                x-init="if (fresh && subscriber) pickSubscriber()"
                @submit="sending = true">
                @csrf
                <input type="hidden" name="submission_token" value="{{ $submissionToken }}">

                <x-ui.card title="Payment">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="method" value="Method" />
                            <select id="method" name="method" class="mt-1 block w-full" x-model="method" required>
                                @foreach ($methods as $method)
                                    @continue($method->value === 'mobile_money' && $gateway === null)
                                    <option value="{{ $method->value }}" @selected($state['method'] === $method->value)>
                                        {{ $method->value === 'mobile_money' ? 'Mobile money prompt'.($gateway === 'simulator' ? ' (simulated)' : '') : $label($method) }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('method')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="purpose" value="Purpose" />
                            <select id="purpose" name="purpose" class="mt-1 block w-full" x-model="purpose" required>
                                @foreach ($purposes as $purpose)
                                    <option value="{{ $purpose->value }}" @selected($state['purpose'] === $purpose->value)>{{ $label($purpose) }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('purpose')" class="mt-2" />
                        </div>

                        <div class="sm:col-span-2">
                            <x-input-label for="account_number" value="Subscriber account number" />
                            <x-text-input id="account_number" name="account_number" type="text" list="subscriber-numbers" class="mt-1 block w-full"
                                maxlength="32" autocomplete="off" :value="$state['number']" x-model="number" @change="pickSubscriber()" />
                            <datalist id="subscriber-numbers">
                                @foreach ($subscriberOptions as $option)
                                    <option value="{{ $option['number'] }}">{{ $option['name'] }}</option>
                                @endforeach
                            </datalist>
                            <p class="macho-form-help" x-text="subscriber ? subscriber.name : (number ? 'This account number will be checked when you submit.' : 'Optional for payments that do not renew service.')"></p>
                            <x-input-error :messages="$errors->get('account_number')" class="mt-2" />
                        </div>

                        <div class="sm:col-span-2" x-show="renewal">
                            <x-input-label for="package_id" value="Package" />
                            <select id="package_id" name="package_id" class="mt-1 block w-full" x-model="packageId" @change="pickPackage()" x-bind:disabled="! renewal">
                                <option value="">Subscriber's current package</option>
                                <template x-for="p in available" :key="p.id">
                                    <option :value="p.id" x-text="p.label" :selected="p.id === packageId"></option>
                                </template>
                            </select>
                            <p class="macho-form-help">Only packages that are on sale are listed.</p>
                            <x-input-error :messages="$errors->get('package_id')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="amount" :value="'Amount ('.$currency.')'" />
                            <x-text-input id="amount" name="amount" type="text" inputmode="decimal" class="mt-1 block w-full" required maxlength="24"
                                :value="$state['amount']" x-model="amount" @focus="$nextTick(() => $el.select())" />
                            <x-input-error :messages="$errors->get('amount')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="payer_phone" value="Payer phone" />
                            <x-text-input id="payer_phone" name="payer_phone" type="tel" class="mt-1 block w-full" maxlength="32"
                                :value="$state['phone']" x-model="phone" x-bind:required="mobile" />
                            <p class="macho-form-help" x-show="mobile">The payment prompt goes to this number.</p>
                            <x-input-error :messages="$errors->get('payer_phone')" class="mt-2" />
                        </div>

                        <div class="sm:col-span-2" x-show="! mobile" style="display: none">
                            <x-input-label for="receipt_number" value="Receipt or bank reference" />
                            <x-text-input id="receipt_number" name="receipt_number" type="text" class="mt-1 block w-full" maxlength="64"
                                :value="old('receipt_number')" x-bind:disabled="mobile" />
                            <p class="macho-form-help">Leave blank to generate a receipt number.</p>
                            <x-input-error :messages="$errors->get('receipt_number')" class="mt-2" />
                        </div>

                        <div class="sm:col-span-2">
                            <x-input-label for="note" value="Note" />
                            <x-text-input id="note" name="note" type="text" class="mt-1 block w-full" maxlength="255" :value="old('note')" />
                            <x-input-error :messages="$errors->get('note')" class="mt-2" />
                        </div>

                        <div class="sm:col-span-2">
                            <input type="hidden" name="renews_service" value="0">
                            <label class="flex items-center gap-2 text-sm text-slate-700" x-show="renewal">
                                <input type="checkbox" name="renews_service" value="1" class="rounded border-slate-300"
                                    @checked($state['renews']) x-model="renews" x-bind:disabled="! renewal">
                                Renew the subscriber's service by one package period
                            </label>
                            <p class="text-sm text-slate-500" x-show="! renewal" style="display: none">Installation and other payments do not renew service.</p>
                        </div>
                    </div>
                </x-ui.card>

                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <a href="{{ route('payments.index') }}" class="macho-inline-link text-sm">Cancel</a>
                    <x-primary-button x-bind:disabled="sending">
                        <span x-text="mobile ? 'Send payment prompt' : 'Record payment'">Save payment</span>
                    </x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
