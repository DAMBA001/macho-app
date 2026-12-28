<x-app-layout>
    <x-slot name="header">
        @include('messaging.partials.header', ['title' => 'Compose message', 'subtitle' => 'Send an SMS to selected subscribers.'])
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('messaging.partials.flash')
            @include('messaging.partials.provider-status')

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <form method="POST" action="{{ route('messages.compose.review') }}" class="grid gap-6 lg:grid-cols-5 lg:items-start"
                  x-data="{
                      options: @js($options),
                      selected: @js($selected),
                      body: @js($body),
                      max: {{ $max }},
                      q: '',
                      type: '',
                      status: '',
                      loading: false,
                      failed: false,
                      request: 0,
                      isSelected(id) { return this.selected.some((item) => item.id === id); },
                      toggle(item) {
                          if (this.isSelected(item.id)) { this.remove(item.id); return; }
                          if (this.selected.length < this.max) { this.selected.push(item); }
                      },
                      remove(id) { this.selected = this.selected.filter((item) => item.id !== id); },
                      selectVisible() {
                          for (const item of this.options) {
                              if (this.selected.length >= this.max) { break; }
                              if (! this.isSelected(item.id)) { this.selected.push(item); }
                          }
                      },
                      async search() {
                          const current = ++this.request;
                          const params = new URLSearchParams({ q: this.q, type: this.type, status: this.status });
                          this.loading = true;
                          this.failed = false;
                          try {
                              const response = await fetch(@js(route('messages.compose.subscribers')) + '?' + params, { headers: { Accept: 'application/json' } });
                              if (! response.ok) { throw new Error(); }
                              const data = await response.json();
                              if (current === this.request) { this.options = data.subscribers; }
                          } catch (error) {
                              if (current === this.request) { this.failed = true; }
                          } finally {
                              if (current === this.request) { this.loading = false; }
                          }
                      },
                      get reachable() { return this.selected.filter((item) => item.phone).length; },
                      get segments() {
                          const text = this.body.trim();
                          if (text === '') { return 0; }
                          const gsm = /^[\n\r\x20-\x7E£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà€]*$/u.test(text);
                          const length = Array.from(text).length;
                          const [single, multi] = gsm ? [160, 153] : [70, 67];
                          return length <= single ? 1 : Math.ceil(length / multi);
                      },
                  }">
                @csrf
                {{-- Keeps a plain message as the form's default action. --}}
                <button type="submit" name="kind" value="manual" class="hidden" tabindex="-1" aria-hidden="true"></button>

                <noscript>
                    @foreach ($selected as $item)
                        <input type="hidden" name="subscriber_ids[]" value="{{ $item['id'] }}">
                    @endforeach
                </noscript>
                <template x-for="item in selected" :key="item.id">
                    <input type="hidden" name="subscriber_ids[]" :value="item.id">
                </template>

                <x-ui.card title="Recipients" :subtitle="'Choose up to '.$max.' subscribers.'" class="lg:col-span-3">
                    <div class="grid gap-3 sm:grid-cols-4">
                        <div class="sm:col-span-2">
                            <x-input-label for="subscriber_search" value="Find subscribers" />
                            <x-text-input id="subscriber_search" type="search" class="mt-1 block w-full text-sm" maxlength="100"
                                          placeholder="Name, account or phone"
                                          x-model="q" @input.debounce.300ms="search()" @keydown.enter.prevent="search()" />
                        </div>
                        <div>
                            <x-input-label for="subscriber_type" value="Type" />
                            <select id="subscriber_type" class="mt-1 block w-full text-sm" x-model="type" @change="search()">
                                <option value="">All types</option>
                                @foreach ($types as $type)
                                    <option value="{{ $type->value }}">{{ $type->value === 'pppoe' ? 'PPPoE' : ucfirst($type->value) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <x-input-label for="subscriber_status" value="Status" />
                            <select id="subscriber_status" class="mt-1 block w-full text-sm" x-model="status" @change="search()">
                                <option value="">All statuses</option>
                                @foreach ($statuses as $status)
                                    <option value="{{ $status->value }}">{{ ucfirst($status->value) }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm">
                        <span class="font-semibold text-slate-800" aria-live="polite" data-selected-count>
                            <span x-text="selected.length">{{ count($selected) }}</span> of {{ $max }} selected
                        </span>
                        <div class="flex gap-4">
                            <button type="button" class="macho-inline-link" @click="selectVisible()">Select listed</button>
                            <button type="button" class="macho-inline-link" @click="selected = []" x-show="selected.length > 0" x-cloak>Clear</button>
                        </div>
                    </div>

                    <p class="mt-2 text-sm text-red-700" x-show="failed" x-cloak>Subscribers could not be loaded. Try again.</p>

                    @if ($options === [])
                        <x-ui.empty-state class="mt-4" label="Subscribers" title="No subscribers yet" message="Add subscribers before sending messages." />
                    @else
                        <ul class="mt-3 max-h-96 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200" :class="{ 'opacity-60': loading }" data-subscriber-list>
                            <template x-for="item in options" :key="item.id">
                                <li>
                                    <label class="flex cursor-pointer items-center gap-3 px-4 py-3 hover:bg-slate-50">
                                        <input type="checkbox" class="rounded border-slate-300 text-cyan-600 focus:ring-cyan-500"
                                               :checked="isSelected(item.id)"
                                               :disabled="! isSelected(item.id) && selected.length >= max"
                                               @change="toggle(item)">
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-semibold text-slate-900" x-text="item.name"></span>
                                            <span class="block truncate text-xs text-slate-500" x-text="item.account_number"></span>
                                        </span>
                                        <span class="text-xs" :class="item.phone ? 'text-slate-600' : 'text-amber-700'" x-text="item.phone || 'No phone'"></span>
                                    </label>
                                </li>
                            </template>
                            <li class="px-4 py-6 text-center text-sm text-slate-500" x-show="options.length === 0" x-cloak>No matching subscribers.</li>
                        </ul>
                        <p class="macho-form-help">Up to {{ (int) config('messaging.compose.search_limit') }} subscribers are listed. Search to find others. Your selection is kept while you search.</p>
                    @endif

                    <div class="mt-4" x-show="selected.length > 0" x-cloak>
                        <p class="mb-2 text-xs font-bold uppercase tracking-wide text-slate-500">Selected</p>
                        <div class="flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                            <template x-for="item in selected" :key="item.id">
                                <button type="button" @click="remove(item.id)" :aria-label="'Remove ' + item.name"
                                        class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-50 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                    <span x-text="item.name"></span><span aria-hidden="true">&times;</span>
                                </button>
                            </template>
                        </div>
                    </div>
                </x-ui.card>

                <div class="space-y-6 lg:col-span-2">
                    <div x-show="selected.length === 1" @if (count($selected) !== 1) x-cloak @endif data-single-subscriber>
                        <x-ui.card>
                            <h3 class="text-base font-bold text-slate-950">Subscriber messages</h3>
                            <p class="mb-3 mt-1 text-sm text-slate-600">Send a prepared message to <strong x-text="selected[0]?.name">{{ $selected[0]['name'] ?? '' }}</strong>.</p>
                            <div class="flex flex-wrap gap-3">
                                @if ($canSendCredentials)
                                    <x-secondary-button type="submit" name="kind" value="credentials" :disabled="! $credentialsEnabled">Send credentials</x-secondary-button>
                                    @unless ($credentialsEnabled)
                                        <p class="text-xs text-slate-500">The credentials template is switched off.</p>
                                    @endunless
                                @endif
                                <x-secondary-button type="submit" name="kind" value="payment_instructions" :disabled="! $instructionsEnabled">Send payment instructions</x-secondary-button>
                                @unless ($instructionsEnabled)
                                    <p class="text-xs text-slate-500">The payment instructions template is switched off.</p>
                                @endunless
                            </div>
                        </x-ui.card>
                    </div>

                    <x-ui.card title="Message">
                        <x-input-label for="body" value="SMS text" />
                        <textarea id="body" name="body" rows="4" maxlength="{{ $maxLength }}" x-model="body" placeholder="Every selected subscriber receives this text." class="mt-1 block w-full text-sm">{{ $body }}</textarea>
                        <p class="macho-form-help">
                            <span x-text="Array.from(body.trim()).length">{{ mb_strlen($body) }}</span> / {{ $maxLength }} characters,
                            <span x-text="segments">0</span> SMS <span x-text="segments === 1 ? 'part' : 'parts'">parts</span>
                        </p>
                        <p class="mt-3 text-sm text-slate-600">
                            <span x-text="reachable">0</span> with a phone number.
                            <span x-show="selected.length > reachable" x-cloak><span x-text="selected.length - reachable"></span> without one will be skipped.</span>
                        </p>
                        <div class="mt-4">
                            <x-primary-button name="kind" value="manual">Review message</x-primary-button>
                        </div>
                    </x-ui.card>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
