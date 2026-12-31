<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Workspace settings</h2>
            <p class="mt-2 text-sm">Branding, support contacts and regional settings for {{ $account->displayName() }}.</p>
        </div>
    </x-slot>

    @php
        $field = 'mt-1 block w-full border-slate-300 rounded-md shadow-sm';
        $color = old('brand_color', $account->brandColor());
        $color = is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : null;
        $defaultColor = config('workspace.default_brand_color');
        $logoLimit = (int) config('workspace.logo.max_kilobytes');
    @endphp

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
            @if (session('status'))
                <x-ui.alert-banner class="mb-5" role="status">{{ session('status') }}</x-ui.alert-banner>
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" class="mb-5" role="alert">Please correct the highlighted fields.</x-ui.alert-banner>
            @endif

            <form method="POST" action="{{ route('workspace.settings.update') }}" enctype="multipart/form-data" class="space-y-6">
                @csrf
                @method('PATCH')

                <x-ui.card title="Branding" subtitle="Shown to your staff across the console.">
                    <div class="space-y-5">
                        <div>
                            <label for="name" class="macho-form-label">Workspace name</label>
                            <input id="name" name="name" type="text" maxlength="255" required class="{{ $field }}"
                                   value="{{ old('name', $account->displayName()) }}">
                            @if ($account->slug)
                                <p class="macho-form-help">Workspace ID: <span class="font-mono">{{ $account->slug }}</span></p>
                            @endif
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>

                        <div>
                            <label for="logo" class="macho-form-label">Logo</label>
                            <div class="mt-2 flex flex-col gap-4 sm:flex-row sm:items-center">
                                @if ($account->logoUrl())
                                    <img src="{{ $account->logoUrl() }}" alt="Current logo" class="h-16 w-16 rounded-xl border border-slate-200 bg-white object-contain p-1">
                                @endif
                                <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp" class="{{ $field }} !mt-0 text-sm">
                            </div>
                            <p class="macho-form-help">PNG, JPEG or WebP, up to {{ $logoLimit >= 1024 ? round($logoLimit / 1024, 1).' MB' : $logoLimit.' KB' }}.</p>
                            @if ($account->logoUrl())
                                <label class="mt-2 inline-flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo')) class="rounded border-slate-300">
                                    Remove current logo
                                </label>
                            @endif
                            <x-input-error :messages="$errors->get('logo')" class="mt-2" />
                        </div>

                        <div x-data="{ color: @js($color ?? ''), fallback: @js($defaultColor) }">
                            <label for="brand_color" class="macho-form-label">Brand colour</label>
                            <div class="mt-1 flex flex-wrap items-center gap-3">
                                <input type="color" aria-label="Pick brand colour"
                                       :value="/^#[0-9a-fA-F]{6}$/.test(color) ? color : fallback"
                                       @input="color = $event.target.value"
                                       class="h-11 w-14 cursor-pointer p-1">
                                <input id="brand_color" name="brand_color" type="text" maxlength="7"
                                       x-model="color" value="{{ $color }}" placeholder="{{ $defaultColor }}"
                                       pattern="#[0-9a-fA-F]{6}"
                                       class="w-32 border-slate-300 font-mono text-sm">
                                <button type="button" x-show="color" x-cloak @click="color = ''" class="macho-inline-link text-sm">Use default</button>
                            </div>
                            <x-input-error :messages="$errors->get('brand_color')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card title="Customer support" subtitle="How customers reach you and the terms they accept.">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label for="support_phone" class="macho-form-label">Support phone</label>
                            <input id="support_phone" name="support_phone" type="tel" maxlength="32" autocomplete="tel" class="{{ $field }}"
                                   value="{{ old('support_phone', $account->support_phone) }}"
                                   placeholder="+{{ config('workspace.countries.'.$account->country_code.'.dial', '256') }}…">
                            <x-input-error :messages="$errors->get('support_phone')" class="mt-2" />
                        </div>
                        <div>
                            <label for="support_email" class="macho-form-label">Support email</label>
                            <input id="support_email" name="support_email" type="email" maxlength="255" class="{{ $field }}"
                                   value="{{ old('support_email', $account->support_email) }}">
                            <x-input-error :messages="$errors->get('support_email')" class="mt-2" />
                        </div>
                        <div class="sm:col-span-2">
                            <label for="terms" class="macho-form-label">Terms and conditions</label>
                            <textarea id="terms" name="terms" rows="8" maxlength="{{ config('workspace.terms_max_length') }}" class="{{ $field }}">{{ old('terms', $account->terms) }}</textarea>
                            <p class="macho-form-help">Plain text only. Any HTML is removed when you save.</p>
                            <x-input-error :messages="$errors->get('terms')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card title="Regional settings">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label for="timezone" class="macho-form-label">Timezone</label>
                            <select id="timezone" name="timezone" required class="{{ $field }}">
                                @foreach ($timezones as $timezone)
                                    <option value="{{ $timezone }}" @selected(old('timezone', $account->timezone) === $timezone)>{{ str_replace('_', ' ', $timezone) }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('timezone')" class="mt-2" />
                        </div>
                        <div>
                            <label for="currency" class="macho-form-label">Currency</label>
                            @if ($currencyLocked)
                                <input id="currency" type="text" value="{{ $account->currency }}" disabled class="{{ $field }} !bg-slate-100 text-slate-500">
                                <p class="macho-form-help">Currency is locked because this workspace has packages or billing records.</p>
                            @else
                                <select id="currency" name="currency" required class="{{ $field }}">
                                    @foreach ($currencies as $currency)
                                        <option value="{{ $currency }}" @selected(old('currency', $account->currency) === $currency)>{{ $currency }}</option>
                                    @endforeach
                                </select>
                                <p class="macho-form-help">Currency locks once the first package or payment is created.</p>
                            @endif
                            <x-input-error :messages="$errors->get('currency')" class="mt-2" />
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
