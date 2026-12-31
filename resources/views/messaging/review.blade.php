@php
    $kind = $review['kind'];
    $count = $review['recipients']->count();
    $skipped = $review['skipped']->count();
    $label = $kind === \App\Enums\MessageEvent::Manual ? 'Manual message' : config('messaging.templates.'.$kind->value.'.label');
    $action = $kind === \App\Enums\MessageEvent::Credentials
        ? route('messages.compose.credentials', $draft)
        : route('messages.compose.send', $draft);
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('messaging.partials.header', ['title' => 'Review message', 'subtitle' => 'Check the recipients and message before sending.'])
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('messaging.partials.flash')
            @include('messaging.partials.provider-status')

            <div class="grid gap-4 grid-cols-1 sm:grid-cols-3">
                <x-ui.stat-card label="Recipients" :value="number_format($count)" :hint="$skipped > 0 ? $skipped.' skipped without a phone number' : null" data-review="recipients" />
                <x-ui.stat-card label="Segments per message" :value="$review['segments']" data-review="segments" />
                <x-ui.stat-card label="Total segments" :value="number_format($review['total_segments'])" data-review="total" />
            </div>

            <x-ui.card :title="$label">
                <p class="whitespace-pre-wrap break-words rounded-xl bg-slate-50 p-4 text-sm text-slate-900">{{ $review['preview'] }}</p>
                @if ($kind === \App\Enums\MessageEvent::Credentials)
                    <p class="macho-form-help">The subscriber's stored password is filled in when the message is sent.</p>
                @endif

                <form method="POST" action="{{ $action }}" class="mt-6 flex flex-wrap items-center gap-4"
                      x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <x-primary-button x-bind:disabled="sending">Send to {{ $count }} {{ \Illuminate\Support\Str::plural('subscriber', $count) }}</x-primary-button>
                    <a href="{{ route('messages.compose', ['draft' => $draft]) }}" class="macho-inline-link text-sm">Back to edit</a>
                </form>
            </x-ui.card>

            <x-ui.table-shell title="Recipients">
                <div class="macho-table macho-table-stacked">
                    <table class="w-full">
                        <thead>
                            <tr>
                                <th>Subscriber</th>
                                <th>Account</th>
                                <th>Phone</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($review['recipients'] as $subscriber)
                                <tr>
                                    <td data-label="Subscriber">{{ $subscriber->name }}</td>
                                    <td data-label="Account">{{ $subscriber->account_number }}</td>
                                    <td data-label="Phone">{{ $phones[$subscriber->id] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.table-shell>

            @if ($skipped > 0)
                <x-ui.card title="Skipped" subtitle="These subscribers have no usable phone number.">
                    <ul class="space-y-1 text-sm text-slate-700">
                        @foreach ($review['skipped'] as $subscriber)
                            <li>{{ $subscriber->name }} ({{ $subscriber->account_number }})</li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
