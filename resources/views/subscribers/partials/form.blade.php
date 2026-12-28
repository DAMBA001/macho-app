@php
    $editing = $subscriber !== null;
    $value = fn (string $field, $default = '') => old($field, $editing ? ($subscriber->{$field} ?? '') : $default);
    $type = old('type', $editing ? $subscriber->type->value : $types[0]->value);
    $typeLabel = fn ($type) => match ($type) { \App\Enums\SubscriberType::Pppoe => 'PPPoE', \App\Enums\SubscriberType::Binding => 'IP/MAC binding', default => ucfirst($type->value) };
    $select = 'mt-1 block w-full';
    $state = [
        'type' => (string) $type,
        'router' => (string) $value('mikrotik_device_id'),
        'packageId' => (string) $value('package_id'),
        'packages' => $packageOptions,
        'original' => $editing ? [
            'type' => $subscriber->type->value,
            'router' => (string) $subscriber->mikrotik_device_id,
            'packageId' => (string) $subscriber->package_id,
        ] : null,
    ];
@endphp

<form method="POST"
      action="{{ $editing ? route('subscribers.update', $subscriber) : route('subscribers.store') }}"
      class="space-y-6"
      x-data="{
          ...@js($state),
          get available() {
              return this.packages.filter((p) => {
                  if (this.original && p.id === this.original.packageId && this.type === this.original.type && this.router === this.original.router) {
                      return true;
                  }
                  if (! p.types.includes(this.type)) return false;
                  return p.routers.length === 0 || p.routers.includes(this.router);
              });
          },
          sync() {
              if (this.packageId && ! this.available.some((p) => p.id === this.packageId)) {
                  this.packageId = '';
              }
          },
      }"
      x-init="sync()">
    @csrf
    @if ($editing)
        @method('PUT')
    @endif

    <x-ui.card title="Service">
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="type" value="Type" />
                <select id="type" name="type" class="{{ $select }}" x-model="type" @change="sync()" required>
                    @foreach ($types as $option)
                        <option value="{{ $option->value }}" @selected($type === $option->value)>{{ $typeLabel($option) }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('type')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="mikrotik_device_id" value="Router" />
                <select id="mikrotik_device_id" name="mikrotik_device_id" class="{{ $select }}" x-model="router" @change="sync()" x-bind:required="type === 'binding'">
                    <option value="">No router</option>
                    @foreach ($routers as $router)
                        <option value="{{ $router->id }}" @selected((string) $value('mikrotik_device_id') === (string) $router->id)>{{ $router->name }}{{ in_array($router->id, $managedRouters, true) ? ' (managed)' : '' }}</option>
                    @endforeach
                </select>
                <p class="macho-form-help" x-show="type === 'binding'" @if ($type !== 'binding') style="display: none" @endif>
                    {{ $managedRouters === [] ? 'No router has a managed connection yet. Set one up on the Routers page first.' : 'Bindings need a managed router.' }}
                </p>
                <x-input-error :messages="$errors->get('mikrotik_device_id')" class="mt-2" />
            </div>

            <div class="sm:col-span-2">
                <x-input-label for="package_id" value="Package" />
                <select id="package_id" name="package_id" class="{{ $select }}" x-model="packageId">
                    <option value="">No package</option>
                    <template x-for="p in available" :key="p.id">
                        <option :value="p.id" x-text="p.label" :selected="p.id === packageId"></option>
                    </template>
                </select>
                <p class="macho-form-help" x-show="available.length === 0" style="display: none">No packages are available for this type and router.</p>
                <p class="macho-form-help" x-show="available.length > 0">Only packages for this type that are available on the chosen router are listed.</p>
                <x-input-error :messages="$errors->get('package_id')" class="mt-2" />
            </div>
        </div>
    </x-ui.card>

    <div x-show="type === 'pppoe' || type === 'binding'" @if (! in_array($type, ['pppoe', 'binding'], true)) style="display: none" @endif>
        <x-ui.card title="Network address">
            <div class="grid gap-4 sm:grid-cols-2">
                <div x-show="type === 'binding'" @if ($type !== 'binding') style="display: none" @endif>
                    <x-input-label for="mac_address" value="MAC address" />
                    <x-text-input id="mac_address" name="mac_address" type="text" class="mt-1 block w-full font-mono" :value="$value('mac_address')" maxlength="32" placeholder="AA:BB:CC:DD:EE:FF" autocomplete="off" x-bind:disabled="type !== 'binding'" />
                    <p class="macho-form-help">The device's MAC address.</p>
                    <x-input-error :messages="$errors->get('mac_address')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="static_ip"><span x-text="type === 'binding' ? 'IP address' : 'Static IP'">{{ $type === 'binding' ? 'IP address' : 'Static IP' }}</span></x-input-label>
                    <x-text-input id="static_ip" name="static_ip" type="text" class="mt-1 block w-full font-mono" :value="$value('static_ip')" maxlength="45" placeholder="10.10.0.50" autocomplete="off" x-bind:disabled="type === 'hotspot'" />
                    <p class="macho-form-help" x-text="type === 'binding' ? 'Optional with a MAC address. Enter at least one of the two.' : 'Optional. Must be unique on this router.'">{{ $type === 'binding' ? 'Optional with a MAC address. Enter at least one of the two.' : 'Optional. Must be unique on this router.' }}</p>
                    <x-input-error :messages="$errors->get('static_ip')" class="mt-2" />
                </div>
            </div>
        </x-ui.card>
    </div>

    <x-ui.card title="Customer">
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <x-input-label for="name" value="Name" />
                <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="$value('name')" required maxlength="255" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="phone" value="Phone" />
                <x-text-input id="phone" name="phone" type="tel" class="mt-1 block w-full" :value="$value('phone')" maxlength="32" />
                <p class="macho-form-help">
                    @if ($callingCode)
                        Local numbers are saved with +{{ $callingCode }}.
                    @else
                        Start with + and the country code.
                    @endif
                </p>
                <x-input-error :messages="$errors->get('phone')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="email" value="Email" />
                <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="$value('email')" maxlength="255" />
                <x-input-error :messages="$errors->get('email')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="site_id" value="Site" />
                <select id="site_id" name="site_id" class="{{ $select }}">
                    <option value="">No site</option>
                    @foreach ($sites as $site)
                        <option value="{{ $site->id }}" @selected((string) $value('site_id') === (string) $site->id)>{{ $site->name }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('site_id')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="address" value="Address" />
                <x-text-input id="address" name="address" type="text" class="mt-1 block w-full" :value="$value('address')" maxlength="255" />
                <x-input-error :messages="$errors->get('address')" class="mt-2" />
            </div>
        </div>
    </x-ui.card>

    <x-ui.card title="Login">
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="username" value="Username" />
                <x-text-input id="username" name="username" type="text" class="mt-1 block w-full" :value="$value('username')" maxlength="128" autocomplete="off" :required="$editing" />
                @unless ($editing)
                    <p class="macho-form-help">Leave blank to generate one from the account number.</p>
                @endunless
                <x-input-error :messages="$errors->get('username')" class="mt-2" />
            </div>

            @if (! $editing || auth()->user()->can('subscribers.view_credentials'))
                <div x-show="type !== 'binding'" @if ($type === 'binding') style="display: none" @endif>
                    <x-input-label for="access_password" :value="$editing ? 'New password' : 'Password'" />
                    <x-text-input id="access_password" name="access_password" type="password" class="mt-1 block w-full" minlength="4" maxlength="64" autocomplete="new-password" x-bind:disabled="type === 'binding'" />
                    <p class="macho-form-help">{{ $editing ? 'Leave blank to keep the current password.' : 'Leave blank to generate a password.' }}</p>
                    <x-input-error :messages="$errors->get('access_password')" class="mt-2" />
                </div>
            @endif
        </div>
    </x-ui.card>

    @unless ($editing)
        <x-ui.alert-banner tone="warning">
            New subscribers have no active time until they are renewed or given an expiry.
            <span x-show="type === 'binding'" @if ($type !== 'binding') style="display: none" @endif>The binding is pushed to the router once access starts.</span>
        </x-ui.alert-banner>
    @endunless

    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
        <a href="{{ $editing ? route('subscribers.show', $subscriber) : route('subscribers.index') }}" class="macho-inline-link text-sm">Cancel</a>
        <x-primary-button>{{ $editing ? 'Save changes' : 'Create subscriber' }}</x-primary-button>
    </div>
</form>
