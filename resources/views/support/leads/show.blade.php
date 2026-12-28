@php
    $select = 'mt-1 block w-full text-sm';
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i');
    $convertErrors = $errors->getBag('convert');
    $linkErrors = $errors->getBag('link');
    $convertValue = function (string $field, string $default = '') use ($convertErrors) {
        $old = $convertErrors->any() ? old($field, '') : $default;

        return is_scalar($old) ? (string) $old : '';
    };
    $typeLabel = fn ($type) => match ($type) { \App\Enums\SubscriberType::Pppoe => 'PPPoE', \App\Enums\SubscriberType::Binding => 'IP/MAC binding', default => ucfirst($type->value) };
    $preferred = collect($packageOptions)->firstWhere('id', (string) $lead->package_id);
    $defaultType = $preferred['types'][0] ?? $types[0]->value;
    $state = [
        'type' => $convertValue('type', $defaultType),
        'router' => $convertValue('mikrotik_device_id', $preferred['routers'][0] ?? ''),
        'packageId' => $convertValue('package_id', $preferred['id'] ?? ''),
        'packages' => $packageOptions,
    ];
    $linkValue = $linkErrors->any() ? old('subscriber_id') : $match?->id;
    $linkValue = is_scalar($linkValue) ? (string) $linkValue : '';
    $package = $lead->package ? $lead->package->name.($lead->package->trashed() ? ' (archived)' : '') : '—';
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <p class="macho-section-title">Lead</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight break-words">{{ $lead->name }}</h2>
                <p class="mt-2 text-sm">Added {{ $when($lead->created_at) }}.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('leads.index') }}" class="macho-dark-action">All leads</a>
                @can('leads.manage')
                    <a href="{{ route('leads.edit', $lead) }}" class="macho-primary-action">Edit lead</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('support.partials.flash')

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2 min-w-0">
                    <x-ui.card title="Details" :subtitle="'Times shown in '.$timezone">
                        <div class="mb-5">@include('support.partials.stage')</div>
                        <dl class="grid gap-4 text-sm sm:grid-cols-2">
                            @foreach ([
                                'Phone' => $lead->phone,
                                'Email' => $lead->email ?: '—',
                                'Address' => $lead->address ?: '—',
                                'Owner' => $lead->assignee?->name ?? 'Unassigned',
                                'Source' => $lead->source ?: '—',
                                'Package' => $package,
                                'Next action' => $lead->next_action ?: '—',
                                'Next action date' => $when($lead->next_action_at) ?? '—',
                            ] as $name => $fact)
                                <div class="min-w-0">
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $name }}</dt>
                                    <dd @class(['mt-1 break-words', 'font-bold text-red-700' => $name === 'Next action date' && $lead->isNextActionOverdue(), 'text-slate-900' => ! ($name === 'Next action date' && $lead->isNextActionOverdue())])>{{ $fact }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @if ($lead->notes)
                            <div class="mt-5 border-t border-slate-100 pt-4">
                                <h4 class="text-xs font-bold uppercase tracking-wide text-slate-500">Notes</h4>
                                <p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $lead->notes }}</p>
                            </div>
                        @endif
                    </x-ui.card>

                    @if ($lead->isConverted())
                        <x-ui.card title="Subscriber" :subtitle="$lead->converted_at ? 'Converted '.$when($lead->converted_at) : null">
                            <div class="text-sm">@include('support.partials.subscriber', ['subscriber' => $lead->subscriber])</div>
                        </x-ui.card>
                    @endif
                </div>

                @if ($canConvert || $canLink)
                    <div class="space-y-6 min-w-0">
                        @if ($canConvert)
                            <x-ui.card title="Convert to subscriber" subtitle="Creates a subscriber with this lead's contact details. Access starts with the first renewal.">
                                <form method="POST" action="{{ route('leads.convert', $lead) }}" class="space-y-4"
                                      x-data="{
                                          ...@js($state),
                                          get available() {
                                              return this.packages.filter((p) => p.types.includes(this.type) && (p.routers.length === 0 || p.routers.includes(this.router)));
                                          },
                                          preferred: @js($preferred['id'] ?? ''),
                                          sync() {
                                              if (this.packageId && ! this.available.some((p) => p.id === this.packageId)) {
                                                  this.packageId = '';
                                              }
                                              if (! this.packageId && this.available.some((p) => p.id === this.preferred)) {
                                                  this.packageId = this.preferred;
                                              }
                                          },
                                      }"
                                      x-init="sync()">
                                    @csrf
                                    <div>
                                        <x-input-label for="type" value="Subscriber type" />
                                        <select id="type" name="type" class="{{ $select }}" x-model="type" @change="sync()" required>
                                            @foreach ($types as $option)
                                                <option value="{{ $option->value }}" @selected($state['type'] === $option->value)>{{ $typeLabel($option) }}</option>
                                            @endforeach
                                        </select>
                                        <x-input-error :messages="$convertErrors->get('type')" class="mt-2" />
                                    </div>
                                    <div>
                                        <x-input-label for="mikrotik_device_id" value="Router" />
                                        <select id="mikrotik_device_id" name="mikrotik_device_id" class="{{ $select }}" x-model="router" @change="sync()" x-bind:required="type === 'binding'">
                                            <option value="">No router</option>
                                            @foreach ($routers as $router)
                                                <option value="{{ $router->id }}" @selected($state['router'] === (string) $router->id)>{{ $router->name }}</option>
                                            @endforeach
                                        </select>
                                        <p class="macho-form-help" x-show="type === 'binding'" @if ($state['type'] !== 'binding') style="display: none" @endif>Bindings need a router with a managed connection.</p>
                                        <x-input-error :messages="$convertErrors->get('mikrotik_device_id')" class="mt-2" />
                                    </div>
                                    <div>
                                        <x-input-label for="package_id" value="Package" />
                                        <select id="package_id" name="package_id" class="{{ $select }}" x-model="packageId" required>
                                            <option value="">Choose a package</option>
                                            <template x-for="p in available" :key="p.id">
                                                <option :value="p.id" x-text="p.label" :selected="p.id === packageId"></option>
                                            </template>
                                        </select>
                                        <p class="macho-form-help" x-show="available.length === 0" style="display: none">No packages are available for this type and router.</p>
                                        <x-input-error :messages="$convertErrors->get('package_id')" class="mt-2" />
                                    </div>
                                    <div>
                                        <x-input-label for="username" value="Username" />
                                        <x-text-input id="username" name="username" type="text" class="mt-1 block w-full text-sm" :value="$convertValue('username')" maxlength="128" autocomplete="off" />
                                        <p class="macho-form-help">Optional. Generated when left empty.</p>
                                        <x-input-error :messages="$convertErrors->get('username')" class="mt-2" />
                                    </div>
                                    <div x-show="type === 'binding'" @if ($state['type'] !== 'binding') style="display: none" @endif>
                                        <x-input-label for="mac_address" value="MAC address" />
                                        <x-text-input id="mac_address" name="mac_address" type="text" class="mt-1 block w-full font-mono text-sm" :value="$convertValue('mac_address')" maxlength="32" placeholder="AA:BB:CC:DD:EE:FF" x-bind:disabled="type !== 'binding'" />
                                        <x-input-error :messages="$convertErrors->get('mac_address')" class="mt-2" />
                                    </div>
                                    <div x-show="type !== 'hotspot'" @if ($state['type'] === 'hotspot') style="display: none" @endif>
                                        <x-input-label for="static_ip" value="IP address" />
                                        <x-text-input id="static_ip" name="static_ip" type="text" class="mt-1 block w-full font-mono text-sm" :value="$convertValue('static_ip')" maxlength="45" placeholder="10.10.0.50" x-bind:disabled="type === 'hotspot'" />
                                        <x-input-error :messages="$convertErrors->get('static_ip')" class="mt-2" />
                                    </div>
                                    <x-primary-button>Convert to subscriber</x-primary-button>
                                </form>
                            </x-ui.card>
                        @endif

                        @if ($canLink)
                            <x-ui.card title="Link an existing subscriber" subtitle="Use this when the lead is already a customer.">
                                <form method="POST" action="{{ route('leads.link', $lead) }}" class="space-y-4">
                                    @csrf
                                    <div>
                                        <x-input-label for="subscriber_id" value="Subscriber" />
                                        <select id="subscriber_id" name="subscriber_id" class="{{ $select }}" required>
                                            <option value="">Choose a subscriber</option>
                                            @foreach ($subscribers as $option)
                                                <option value="{{ $option->id }}" @selected($linkValue === (string) $option->id)>{{ $option->name }} · {{ $option->account_number }}{{ $option->phone ? ' · '.$option->phone : '' }}</option>
                                            @endforeach
                                        </select>
                                        @if ($match)
                                            <p class="macho-form-help">{{ $match->name }} has the same phone number.</p>
                                        @endif
                                        <x-input-error :messages="$linkErrors->get('subscriber_id')" class="mt-2" />
                                    </div>
                                    <button type="submit" class="macho-secondary-action">Link subscriber</button>
                                </form>
                            </x-ui.card>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
