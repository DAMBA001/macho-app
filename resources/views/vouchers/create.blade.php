<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Vouchers</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Generate vouchers</h2>
                <p class="mt-2 text-sm">Each code gives one period of the chosen package.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('vouchers.index') }}" class="macho-dark-action">Back to vouchers</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @if ($packages->isEmpty())
                <x-ui.card>
                    @can('packages.manage')
                        <x-ui.empty-state label="Vouchers" title="No packages available" message="Add a live or hidden package before generating vouchers." action="Add package" :href="route('packages.create')" />
                    @else
                        <x-ui.empty-state label="Vouchers" title="No packages available" message="A live or hidden package is needed before vouchers can be generated." />
                    @endcan
                </x-ui.card>
            @else
                <form method="POST" action="{{ route('vouchers.store') }}" class="space-y-6"
                      x-data="{ prefix: @js(is_string(old('prefix')) ? old('prefix') : ''), length: @js(is_numeric(old('length')) ? (int) old('length') : $defaultLength) }">
                    @csrf
                    <input type="hidden" name="submission_token" value="{{ $submissionToken }}">

                    <x-ui.card title="Batch">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="sm:col-span-2">
                                <x-input-label for="package_id" value="Package" />
                                <select id="package_id" name="package_id" required class="mt-1 block w-full text-sm">
                                    <option value="">Choose a package</option>
                                    @foreach ($packages as $package)
                                        <option value="{{ $package->id }}" @selected((string) old('package_id') === (string) $package->id)>
                                            {{ $package->name }} · {{ $package->price()->format() }} / {{ \App\Services\Vouchers\VoucherPackages::duration($package) }}{{ $package->status->value === 'hidden' ? ' (hidden)' : '' }}{{ $package->supports(\App\Enums\SubscriberType::Hotspot) ? '' : ' (PPPoE, existing subscribers only)' }}
                                        </option>
                                    @endforeach
                                </select>
                                <x-input-error :messages="$errors->get('package_id')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="quantity" value="Number of vouchers" />
                                <x-text-input id="quantity" name="quantity" type="number" min="1" :max="$maxBatch" required class="mt-1 block w-full" :value="old('quantity', min(10, $maxBatch))" />
                                <p class="mt-1 text-xs text-slate-500">Up to {{ number_format($maxBatch) }} per batch.</p>
                                <x-input-error :messages="$errors->get('quantity')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="expires_at" value="Expires (optional)" />
                                <x-text-input id="expires_at" name="expires_at" type="datetime-local" class="mt-1 block w-full" :value="old('expires_at')" />
                                <p class="mt-1 text-xs text-slate-500">In {{ $timezone }}. Leave empty for no expiry.</p>
                                <x-input-error :messages="$errors->get('expires_at')" class="mt-2" />
                            </div>
                            <div class="sm:col-span-2">
                                <x-input-label for="name" value="Batch name (optional)" />
                                <x-text-input id="name" name="name" type="text" maxlength="255" class="mt-1 block w-full" :value="old('name')" placeholder="e.g. Market day" />
                                <x-input-error :messages="$errors->get('name')" class="mt-2" />
                            </div>
                        </div>
                    </x-ui.card>

                    <x-ui.card title="Codes" subtitle="Random characters leave out 0, O, 1, I and L so codes are easy to read.">
                        <div class="grid gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label for="code_type" value="Code type" />
                                <select id="code_type" name="code_type" required class="mt-1 block w-full text-sm">
                                    <option value="alphanumeric" @selected(old('code_type', 'alphanumeric') === 'alphanumeric')>Letters and digits</option>
                                    <option value="numeric" @selected(old('code_type') === 'numeric')>Digits only</option>
                                </select>
                                <x-input-error :messages="$errors->get('code_type')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="length" value="Random length" />
                                <x-text-input id="length" name="length" type="number" :min="$minLength" :max="$maxLength" required class="mt-1 block w-full" :value="old('length', $defaultLength)" x-model.number="length" />
                                <x-input-error :messages="$errors->get('length')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="prefix" value="Prefix (optional)" />
                                <x-text-input id="prefix" name="prefix" type="text" :maxlength="$maxPrefix" pattern="[A-Za-z0-9]*" class="mt-1 block w-full font-mono uppercase" :value="old('prefix')" x-model="prefix" placeholder="e.g. WEB" />
                                <x-input-error :messages="$errors->get('prefix')" class="mt-2" />
                            </div>
                        </div>
                        <p class="mt-4 text-xs text-slate-500">
                            Total length <span x-text="prefix.trim().length + (Number(length) || 0)"></span> of at most {{ $maxLength }} characters.
                        </p>
                    </x-ui.card>

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <a href="{{ route('vouchers.index') }}" class="macho-inline-link text-sm">Cancel</a>
                        <x-primary-button>Generate vouchers</x-primary-button>
                    </div>
                </form>
            @endif
        </div>
    </div>
</x-app-layout>
