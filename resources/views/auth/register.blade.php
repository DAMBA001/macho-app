<x-guest-layout>
    <form method="POST" action="{{ route('register') }}">
        @csrf

        <!-- Full Name -->
        <div>
            <x-input-label for="name" :value="__('Your Name')" />
            <x-text-input id="name" class="block mt-1 w-full"
                          type="text"
                          name="name"
                          :value="old('name')"
                          required
                          autofocus
                          autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Company Name -->
        <div class="mt-4">
            <x-input-label for="company_name" :value="__('ISP / Company Name')" />
            <x-text-input id="company_name" class="block mt-1 w-full"
                          type="text"
                          name="company_name"
                          :value="old('company_name')"
                          required
                          autocomplete="organization" />
            <x-input-error :messages="$errors->get('company_name')" class="mt-2" />
        </div>

        <!-- Country -->
        @php
            $selectedCountry = old('country_code', $defaultCountry);
            $selectedCountry = is_string($selectedCountry) && isset($countries[$selectedCountry]) ? $selectedCountry : $defaultCountry;
            $countryDefaults = collect($countries)->map(fn (array $country) => $country['currency'].' · '.str_replace('_', ' ', $country['timezone']));
        @endphp
        <div class="mt-4" x-data="{ country: @js($selectedCountry), defaults: @js($countryDefaults) }">
            <x-input-label for="country_code" :value="__('Country')" />
            <select id="country_code" name="country_code" required autocomplete="country"
                    x-model="country"
                    aria-describedby="country_code_help"
                    class="mt-1 block w-full rounded-md border-slate-300 shadow-sm focus:border-cyan-500 focus:ring-cyan-500">
                @foreach ($countries as $code => $country)
                    <option value="{{ $code }}" @selected($selectedCountry === $code)>{{ $country['name'] }}</option>
                @endforeach
            </select>
            <p id="country_code_help" class="mt-1 text-xs text-slate-500">
                {{ __('Currency and timezone:') }}
                <span x-text="defaults[country]">{{ $countryDefaults[$selectedCountry] ?? '' }}</span>
            </p>
            <x-input-error :messages="$errors->get('country_code')" class="mt-2" />
        </div>

        <!-- Phone -->
        <div class="mt-4">
            <x-input-label for="phone" :value="__('Phone Number')" />
            <x-text-input id="phone" class="block mt-1 w-full"
                          type="text"
                          name="phone"
                          :value="old('phone')"
                          autocomplete="tel" />
            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div class="mt-4">
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full"
                          type="email"
                          name="email"
                          :value="old('email')"
                          required
                          autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full"
                          type="password"
                          name="password"
                          required
                          autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />

            <x-text-input id="password_confirmation" class="block mt-1 w-full"
                          type="password"
                          name="password_confirmation"
                          required
                          autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="mt-4 text-sm text-gray-600">
            One free MikroTik scan is allowed per gateway device. Continued monitoring requires a monthly subscription.
        </div>

        <div class="mt-4 flex flex-col-reverse items-stretch gap-3 sm:flex-row sm:items-center sm:justify-end">
            <a class="rounded-md text-center text-sm text-slate-600 underline hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-cyan-500 focus:ring-offset-2 sm:text-left"
               href="{{ route('login') }}">
                {{ __('Already registered?') }}
            </a>

            <x-primary-button class="w-full sm:ms-4 sm:w-auto">
                {{ __('Create MACHO APP Account') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
