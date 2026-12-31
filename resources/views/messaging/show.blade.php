@php
    $time = fn ($value) => $value?->setTimezone($timezone)->format('j M Y, H:i:s') ?? '—';
    $providerName = match ($message->integration?->provider) {
        'simulator' => 'Simulator',
        'africastalking' => "Africa's Talking (sandbox)",
        null => '—',
        default => $message->integration->provider,
    };
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('messaging.partials.header', ['title' => 'Message to '.$message->recipient, 'subtitle' => $message->eventLabel()])
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <a href="{{ route('messages.index') }}" class="macho-inline-link text-sm">Back to delivery log</a>

            @if ($message->isSimulated())
                <x-ui.alert-banner tone="warning"><strong>Simulated message.</strong> This message was recorded locally and was not sent to a phone.</x-ui.alert-banner>
            @endif

            <x-ui.card title="Message">
                <div class="mb-4">@include('messaging.partials.status')</div>
                @php $hidden = $message->hiddenReason(auth()->user()); @endphp
                @if ($hidden === 'credentials')
                    <p class="text-sm text-slate-500">This message contains credentials you cannot view.</p>
                @elseif ($hidden === 'voucher')
                    <p class="text-sm text-slate-500">This message contains a voucher code you cannot view.</p>
                @else
                    <p class="whitespace-pre-wrap break-words rounded-xl bg-slate-50 p-4 text-sm text-slate-900">{{ $message->body }}</p>
                @endif
                @if ($message->error)
                    <p class="mt-3 text-sm text-red-700">{{ $message->error }}</p>
                @endif
            </x-ui.card>

            <x-ui.card title="Delivery" :subtitle="'Times shown in '.$timezone">
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-slate-500">Recipient</dt><dd class="font-semibold">{{ $message->recipient }}</dd></div>
                    <div>
                        <dt class="text-slate-500">Subscriber</dt>
                        <dd class="font-semibold">
                            @if ($message->subscriber && ! $message->subscriber->trashed() && auth()->user()->can('subscribers.view'))
                                <a href="{{ route('subscribers.show', $message->subscriber) }}" class="macho-inline-link">{{ $message->subscriber->name }}</a>
                            @else
                                {{ $message->subscriber?->name ?? '—' }}
                            @endif
                        </dd>
                    </div>
                    <div><dt class="text-slate-500">Provider</dt><dd class="font-semibold">{{ $providerName }}</dd></div>
                    <div><dt class="text-slate-500">Provider reference</dt><dd class="break-all font-mono text-xs">{{ $message->provider_reference ?? '—' }}</dd></div>
                    <div><dt class="text-slate-500">Created</dt><dd class="font-semibold">{{ $time($message->created_at) }}</dd></div>
                    <div><dt class="text-slate-500">Sent</dt><dd class="font-semibold">{{ $time($message->sent_at) }}</dd></div>
                    <div><dt class="text-slate-500">Delivered</dt><dd class="font-semibold">{{ $time($message->delivered_at) }}</dd></div>
                    <div><dt class="text-slate-500">SMS parts</dt><dd class="font-semibold">{{ $message->segments }}</dd></div>
                    <div><dt class="text-slate-500">Cost</dt><dd class="font-semibold">{{ $message->cost_minor === null ? '—' : (new \App\Support\Money($message->cost_minor, $currency))->format() }}</dd></div>
                    <div><dt class="text-slate-500">Triggered by</dt><dd class="font-semibold">{{ $message->user?->name ?? 'System' }}</dd></div>
                </dl>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
