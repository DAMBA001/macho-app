@php
    $canEdit = auth()->user()->can('messages.send');
    $max = (int) config('messaging.max_body_length');
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('messaging.partials.header', ['title' => 'Message templates', 'subtitle' => 'Edit the automatic SMS messages sent to subscribers.'])
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('messaging.partials.flash')

            <x-ui.card title="Reminder timing" subtitle="How long before expiry the expiry reminder is sent.">
                <form method="POST" action="{{ route('messages.reminders.update') }}" class="flex flex-wrap items-end gap-4">
                    @csrf
                    @method('PUT')
                    <div>
                        <x-input-label for="reminder_hours" value="Hours before expiry" />
                        <x-text-input id="reminder_hours" name="reminder_hours" type="number" min="0" max="{{ config('messaging.reminders.max_hours') }}" class="mt-1 block w-40" :value="old('reminder_hours', $reminderHours)" :disabled="! $canEdit" required />
                    </div>
                    @if ($canEdit)
                        <x-primary-button>Save timing</x-primary-button>
                    @endif
                </form>
                <p class="macho-form-help">Set 0 to stop reminders. Packages that last no longer than this period are skipped.</p>
                <x-input-error :messages="$errors->getBag('reminders')->get('reminder_hours')" class="mt-2" />
            </x-ui.card>

            @foreach ($templates as $template)
                @php
                    $key = $template['event'];
                    $bag = $errors->getBag($key);
                    $retry = $bag->any();
                    $body = $retry ? old('body', $template['body']) : $template['body'];
                    $enabled = $retry ? (bool) old('is_enabled') : $template['enabled'];
                @endphp
                <x-ui.card :id="$key" :title="$template['label']" :subtitle="$template['description']">
                    <form method="POST" action="{{ route('messages.templates.update', $key) }}" class="space-y-4"
                          x-data="{
                              body: @js($body),
                              fallback: @js($template['default']),
                              touched: false,
                              insert(token) {
                                  const el = $refs.body;
                                  const start = this.touched ? el.selectionStart : this.body.length;
                                  const end = this.touched ? el.selectionEnd : this.body.length;
                                  const before = this.body.slice(0, start);
                                  const pad = before !== '' && ! /\s$/.test(before) ? ' ' : '';
                                  this.body = before + pad + token + this.body.slice(end);
                                  const caret = start + pad.length + token.length;
                                  this.$nextTick(() => { el.focus(); el.setSelectionRange(caret, caret); });
                              },
                          }">
                        @csrf
                        @method('PUT')

                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-800">
                                <input type="hidden" name="is_enabled" value="0">
                                <input type="checkbox" name="is_enabled" value="1" @checked($enabled) @disabled(! $canEdit) class="rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
                                Send this message
                            </label>
                            <x-ui.status-badge :status="$template['enabled'] ? 'active' : 'off'">{{ $template['enabled'] ? 'On' : 'Off' }}</x-ui.status-badge>
                        </div>

                        <div>
                            <x-input-label :for="'body_'.$key" value="Message" />
                            <textarea id="body_{{ $key }}" name="body" rows="3" maxlength="{{ $max }}" x-ref="body" x-model="body" @focus="touched = true" @disabled(! $canEdit) required class="mt-1 block w-full text-sm">{{ $body }}</textarea>
                            <p class="macho-form-help"><span x-text="body.length">{{ mb_strlen($body) }}</span> characters before variables are filled in.</p>
                            <x-input-error :messages="$bag->get('body')" class="mt-2" />
                        </div>

                        <div class="flex flex-wrap gap-2">
                            @foreach ($template['variables'] as $variable)
                                @php $token = '{'.'{'.$variable.'}'.'}'; @endphp
                                <button type="button" title="{{ config('messaging.variable_labels.'.$variable) }}" @disabled(! $canEdit)
                                        @click="insert(@js($token))"
                                        class="rounded-md border border-slate-200 bg-slate-50 px-2 py-1 font-mono text-xs text-slate-700 hover:bg-slate-100">{{ $token }}</button>
                            @endforeach
                        </div>

                        <div class="rounded-xl bg-slate-50 p-3 text-sm text-slate-700">
                            <p class="mb-1 text-xs font-bold uppercase tracking-wide text-slate-500">Saved preview</p>
                            <p class="whitespace-pre-wrap break-words">{{ $template['preview'] }}</p>
                        </div>

                        @if ($canEdit)
                            <div class="flex flex-wrap items-center gap-4">
                                <x-primary-button>Save template</x-primary-button>
                                <button type="button" class="macho-inline-link text-sm" @click="body = fallback">Use default text</button>
                            </div>
                        @endif
                    </form>
                </x-ui.card>
            @endforeach
        </div>
    </div>
</x-app-layout>
