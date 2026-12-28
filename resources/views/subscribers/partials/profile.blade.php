@php
    $activeTab = $profile['active'];
    $records = $profile['records'];
    $tabLabel = $profile['tabs'][$activeTab]['label'];
    $time = fn ($date) => $date?->copy()->setTimezone($timezone)->format('j M Y, H:i') ?? '—';
    $words = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : (string) $value));
    $packageName = fn ($package) => $package ? $package->name.($package->trashed() ? ' (archived)' : '') : null;
@endphp

<section id="profile" class="macho-card scroll-mt-24 lg:scroll-mt-6" aria-label="Subscriber records">
    <nav class="flex flex-wrap gap-2 border-b border-slate-100 px-4 py-4 sm:px-6" aria-label="Subscriber profile tabs">
        @foreach ($profile['tabs'] as $key => $tab)
            <a href="{{ $tab['href'] }}" data-profile-tab="{{ $key }}" @if ($key === $activeTab) aria-current="page" @endif
               class="inline-flex items-center gap-2 rounded-xl border px-3 py-2 text-sm font-bold transition {{ $key === $activeTab ? 'border-slate-950 bg-slate-950 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-cyan-300 hover:bg-cyan-50' }}">
                {{ $tab['label'] }}
                <span class="rounded-full px-2 text-xs {{ $key === $activeTab ? 'bg-white/15 text-white' : 'bg-slate-100 text-slate-600' }}">{{ number_format($tab['count']) }}</span>
            </a>
        @endforeach
    </nav>

    <div class="space-y-4 p-4 sm:p-6" data-profile-panel="{{ $activeTab }}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h3 class="text-lg font-black text-slate-950">{{ $tabLabel }}</h3>
            @if ($profile['more'] !== null && $records->total() > 0)
                <a href="{{ $profile['more'] }}" class="macho-inline-link text-sm">Open in {{ $tabLabel }}</a>
            @endif
        </div>

        @if ($activeTab === 'notes')
            @can('subscribers.update')
                @php $noteErrors = $errors->getBag('notes'); @endphp
                <form method="POST" action="{{ route('subscribers.notes.store', $subscriber) }}" class="space-y-3">
                    @csrf
                    <div>
                        <x-input-label for="note_body" value="New note" />
                        <textarea id="note_body" name="body" rows="3" maxlength="{{ \App\Services\Subscribers\SubscriberNotes::maxLength() }}" required
                                  class="mt-1 block w-full" placeholder="Visible to staff in this workspace">{{ $noteErrors->any() && is_string(old('body')) ? old('body') : '' }}</textarea>
                        <x-input-error :messages="$noteErrors->get('body')" class="mt-2" />
                    </div>
                    <x-primary-button>Add note</x-primary-button>
                </form>
            @endcan
        @endif

        @if ($records->isEmpty())
            @if ($records->total() > 0)
                <x-ui.empty-state :label="$tabLabel" title="No more records" message="This page is past the end of the list." action="First page" :href="$profile['tabs'][$activeTab]['href']" />
            @else
                <x-ui.empty-state :label="$tabLabel" :title="'No '.strtolower($tabLabel).' yet'" :message="match ($activeTab) {
                    'sessions' => 'Sessions appear here when this subscriber connects through a router.',
                    'payments' => 'Payments made for this subscriber will appear here.',
                    'invoices' => 'Invoices issued to this subscriber will appear here.',
                    'messages' => 'Messages sent to this subscriber will appear here.',
                    default => 'Notes from your team about this subscriber will appear here.',
                }" />
            @endif
        @elseif ($activeTab === 'notes')
            <ul class="divide-y divide-slate-100">
                @foreach ($records as $note)
                    <li class="py-4 first:pt-0">
                        <p class="text-xs text-slate-500"><span class="font-bold text-slate-700">{{ $note->user?->name ?? 'Former staff member' }}</span> · {{ $time($note->created_at) }}</p>
                        <p class="mt-1 whitespace-pre-wrap break-words text-sm text-slate-900">{{ $note->body }}</p>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="macho-table macho-table-stacked">
                <table class="w-full">
                    @if ($activeTab === 'sessions')
                        @php $format = \App\Services\Sessions\SessionFormat::class; @endphp
                        <thead><tr><th>Started</th><th>Connection</th><th>Usage</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($records as $session)
                                <tr>
                                    <td data-label="Started">
                                        {{ $time($session->started_at) }}
                                        <div class="text-xs text-slate-500">{{ $format::duration($session->started_at, $session->stopped_at) }}</div>
                                    </td>
                                    <td data-label="Connection">
                                        {{ $session->router?->name ?? '—' }}
                                        <div class="text-xs text-slate-500">{{ collect([$session->framed_ip, $session->mac_address])->filter()->implode(' · ') }}</div>
                                    </td>
                                    <td data-label="Usage" class="whitespace-nowrap">
                                        {{ $format::bytes($session->totalBytes()) }}
                                        <div class="text-xs text-slate-500">↓ {{ $format::bytes($session->download_bytes) }} ↑ {{ $format::bytes($session->upload_bytes) }}</div>
                                    </td>
                                    <td data-label="Status">
                                        @if ($session->isOnline())
                                            <x-ui.status-badge status="online">Online</x-ui.status-badge>
                                        @else
                                            <x-ui.status-badge status="unknown">Ended</x-ui.status-badge>
                                            @if ($session->terminate_cause)
                                                <div class="mt-1 text-xs text-slate-500">{{ str_replace('-', ' ', $session->terminate_cause) }}</div>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    @elseif ($activeTab === 'payments')
                        <thead><tr><th>Payment</th><th>Amount</th><th>For</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($records as $payment)
                                <tr>
                                    <td data-label="Payment">
                                        <a href="{{ route('payments.show', $payment) }}" class="macho-inline-link">{{ $payment->receipt_number ?? 'Payment #'.$payment->id }}</a>
                                        <div class="text-xs text-slate-500">{{ $time($payment->confirmed_at ?? $payment->created_at) }}</div>
                                    </td>
                                    <td data-label="Amount" class="whitespace-nowrap">
                                        <span class="font-bold text-slate-900">{{ $payment->amount()->format() }}</span>
                                        @if ($payment->method)
                                            <div class="text-xs text-slate-500">{{ $words($payment->method) }}</div>
                                        @endif
                                    </td>
                                    <td data-label="For">
                                        {{ $payment->purpose ? $words($payment->purpose) : '—' }}
                                        @if ($payment->package)
                                            <div class="text-xs text-slate-500">{{ $packageName($payment->package) }}</div>
                                        @endif
                                    </td>
                                    <td data-label="Status">@include('payments.partials.status')</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @elseif ($activeTab === 'invoices')
                        <thead><tr><th>Invoice</th><th>Total</th><th>Due</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($records as $invoice)
                                <tr>
                                    <td data-label="Invoice">
                                        <a href="{{ route('invoices.show', $invoice) }}" class="macho-inline-link">{{ $invoice->number }}</a>
                                        <div class="text-xs text-slate-500">{{ $time($invoice->issued_at ?? $invoice->created_at) }}</div>
                                    </td>
                                    <td data-label="Total" class="whitespace-nowrap">
                                        <span class="font-bold text-slate-900">{{ $invoice->total()->format() }}</span>
                                        @if ($invoice->isOpen() && $invoice->paid_minor > 0)
                                            <div class="text-xs text-slate-500">{{ $invoice->balance()->format() }} left</div>
                                        @endif
                                    </td>
                                    <td data-label="Due">{{ $invoice->due_at?->copy()->setTimezone($timezone)->format('j M Y') ?? '—' }}</td>
                                    <td data-label="Status">@include('invoicing.partials.status')</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @elseif ($activeTab === 'messages')
                        <thead><tr><th>Sent</th><th>Message</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($records as $message)
                                @php $hidden = $message->hiddenReason(auth()->user()); @endphp
                                <tr>
                                    <td data-label="Sent" class="xl:whitespace-nowrap">
                                        <a href="{{ route('messages.show', $message) }}" class="macho-inline-link">{{ $time($message->sent_at ?? $message->created_at) }}</a>
                                        <div class="text-xs text-slate-500">{{ $message->eventLabel() }}</div>
                                    </td>
                                    <td data-label="Message">
                                        @if ($hidden !== null)
                                            <span class="text-slate-500">{{ match ($hidden) {
                                                'credentials' => 'Hidden credentials',
                                                'voucher' => 'Hidden voucher code',
                                                default => 'Hidden message',
                                            } }}</span>
                                        @else
                                            {{ \Illuminate\Support\Str::limit($message->body, 120) }}
                                        @endif
                                    </td>
                                    <td data-label="Status">@include('messaging.partials.status')</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endif
                </table>
            </div>
        @endif

        <x-ui.pagination :items="$records" />
    </div>
</section>
