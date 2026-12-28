<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Voucher</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Voucher #{{ $voucher->id }}</h2>
                <p class="mt-2 text-sm">{{ $voucher->package?->name }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('vouchers.batches.show', $voucher->voucher_batch_id) }}" class="macho-dark-action">Back to batch</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('vouchers.partials.flash', ['hideErrors' => $canSend && $voucher->isUsable() && $errors->has('phone')])

            <x-ui.card>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="text-2xl">@include('vouchers.partials.code')</div>
                    @include('vouchers.partials.status')
                </div>
                @cannot('vouchers.manage')
                    <p class="mt-2 text-xs text-slate-500">Only staff who manage vouchers can see full codes.</p>
                @endcannot

                <dl class="mt-6 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-slate-500">Batch</dt><dd class="mt-1 font-semibold"><a href="{{ route('vouchers.batches.show', $voucher->voucher_batch_id) }}" class="macho-inline-link">{{ $voucher->batch?->name }}</a></dd></div>
                    <div><dt class="text-slate-500">Package</dt><dd class="mt-1 font-semibold">{{ $voucher->package?->name }}{{ $voucher->package?->trashed() ? ' (archived)' : '' }}</dd></div>
                    <div><dt class="text-slate-500">Price</dt><dd class="mt-1 font-semibold">{{ $voucher->batch?->unitPrice()->format() }}</dd></div>
                    <div><dt class="text-slate-500">Expires</dt><dd class="mt-1 font-semibold">{{ $voucher->expires_at?->setTimezone($timezone)->format('j M Y, H:i') ?? 'Never' }}</dd></div>
                    <div><dt class="text-slate-500">Created by</dt><dd class="mt-1 font-semibold">{{ $voucher->batch?->creator?->name ?? 'System' }}</dd></div>
                    @if ($voucher->redeemed_at)
                        <div><dt class="text-slate-500">Redeemed</dt><dd class="mt-1 font-semibold">{{ $voucher->redeemed_at->setTimezone($timezone)->format('j M Y, H:i') }}</dd></div>
                    @endif
                    @if ($voucher->subscriber)
                        <div>
                            <dt class="text-slate-500">Redeemed by</dt>
                            <dd class="mt-1 font-semibold">
                                @if (! $voucher->subscriber->trashed() && auth()->user()->can('subscribers.view'))
                                    <a href="{{ route('subscribers.show', $voucher->subscriber) }}" class="macho-inline-link">{{ $voucher->subscriber->name }}</a>
                                @else
                                    {{ $voucher->subscriber->name }}
                                @endif
                                <span class="text-slate-500">({{ $voucher->subscriber->account_number }})</span>
                            </dd>
                        </div>
                    @endif
                    @if ($voucher->redeemed_mac)
                        <div><dt class="text-slate-500">Device</dt><dd class="mt-1 font-mono">{{ $voucher->redeemed_mac }}</dd></div>
                    @endif
                </dl>
            </x-ui.card>

            @if ($canSend && ($voucher->isUsable() || $messages->isNotEmpty()))
                <x-ui.card title="Send by SMS" subtitle="Send this code to any phone number.">
                    @if ($voucher->isUsable())
                        <form method="POST" action="{{ route('vouchers.sms.send', $voucher) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                            @csrf
                            <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
                            <div class="flex-1">
                                <x-input-label for="phone" value="Phone number" />
                                <x-text-input id="phone" name="phone" type="tel" maxlength="32" required class="mt-1 block w-full" :value="old('phone')" placeholder="Enter a phone number" />
                            </div>
                            <x-primary-button>Send SMS</x-primary-button>
                        </form>
                        <x-input-error :messages="$errors->get('phone')" class="mt-2" />
                    @endif

                    @if ($messages->isNotEmpty())
                        <ul class="mt-6 divide-y divide-slate-100">
                            @foreach ($messages as $message)
                                <li class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                                    <div>
                                        <span class="font-semibold">{{ $message->recipient }}</span>
                                        <x-ui.status-badge :status="$message->status->value === 'delivered' ? 'success' : ($message->status->value === 'queued' ? 'pending' : $message->status->value)">{{ ucfirst($message->status->value) }}</x-ui.status-badge>
                                        <div class="text-xs text-slate-500">{{ $message->created_at?->setTimezone($timezone)->format('j M Y, H:i') }}</div>
                                    </div>
                                    @if ($voucher->isUsable())
                                        <form method="POST" action="{{ route('vouchers.sms.resend', [$voucher, $message->id]) }}">
                                            @csrf
                                            <input type="hidden" name="submission_token" value="{{ \Illuminate\Support\Str::uuid() }}">
                                            <button type="submit" class="macho-secondary-action">Resend</button>
                                        </form>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            @endif

            @can('vouchers.manage')
                @if ($voucher->isUsable())
                    <x-ui.delete-panel :action="route('vouchers.destroy', $voucher)" title="Delete voucher"
                        message="Remove this unused voucher. The code will stop working." label="Delete voucher" />
                @endif
            @endcan
        </div>
    </div>
</x-app-layout>
