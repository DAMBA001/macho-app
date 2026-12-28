@php
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i') ?? 'No expiry';
    $typeLabel = match ($subscriber->type) { \App\Enums\SubscriberType::Pppoe => 'PPPoE', \App\Enums\SubscriberType::Binding => 'IP/MAC binding', default => ucfirst($subscriber->type->value) };
    $details = [
        'Account number' => $subscriber->account_number,
        'Username' => $subscriber->username,
        'Type' => $typeLabel,
        'Package' => $subscriber->package ? $subscriber->package->name.($subscriber->package->trashed() ? ' (archived)' : '') : null,
        'Router' => $subscriber->router?->name,
        'Site' => $subscriber->site?->name,
        'Phone' => $subscriber->phone,
        'Email' => $subscriber->email,
        'Address' => $subscriber->address,
        'Expires' => $when($subscriber->expires_at),
    ];
    if ($subscriber->expires_at && $subscriber->grace_until?->greaterThan($subscriber->expires_at)) {
        $details['Grace until'] = $when($subscriber->grace_until);
    }
    if ($subscriber->type === \App\Enums\SubscriberType::Pppoe || $subscriber->static_ip) {
        $details[$subscriber->type === \App\Enums\SubscriberType::Binding ? 'IP address' : 'Static IP'] = $subscriber->static_ip;
    }
    if ($subscriber->type === \App\Enums\SubscriberType::Binding || $subscriber->mac_address) {
        $details['MAC address'] = $subscriber->mac_address;
    }
    $used = (int) $subscriber->data_used_bytes;
    $details['Data used'] = ($used >= 1_000_000_000 ? number_format($used / 1_000_000_000, 2).' GB' : number_format($used / 1_000_000, 1).' MB')
        .($subscriber->usage_period_started_at ? ' since '.$when($subscriber->usage_period_started_at) : '');
    if ($subscriber->package?->hasFairUse()) {
        $fairUse = $subscriber->package->fairUseAt($used);
        $details['Fair use'] = match ($fairUse) {
            \App\Models\Package::FUP_THROTTLE => 'Slowed to '.\App\Services\Packages\PackageUnits::speed((int) ($subscriber->package->fup_download_kbps ?? $subscriber->package->download_kbps))
                .' / '.\App\Services\Packages\PackageUnits::speed((int) ($subscriber->package->fup_upload_kbps ?? $subscriber->package->upload_kbps)).' until renewal',
            \App\Models\Package::FUP_BLOCK => 'Blocked until renewal',
            default => \App\Services\Packages\PackageUnits::FAIR_USE_ACTIONS[$subscriber->package->fup_action].' after '.\App\Services\Packages\PackageUnits::data($subscriber->package->fup_limit_bytes),
        };
    }
    if ($subscriber->status === \App\Enums\SubscriberStatus::Paused && $subscriber->paused_until) {
        $details['Paused until'] = $when($subscriber->paused_until);
    }
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">{{ $subscriber->account_number }}</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $subscriber->name }}</h2>
                <p class="mt-2 text-sm">{{ $typeLabel }} subscriber · {{ $subscriber->username }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('subscribers.index') }}" class="macho-dark-action">All subscribers</a>
                @can('subscribers.update')
                    <a href="{{ route('subscribers.edit', $subscriber) }}" class="macho-primary-action">Edit</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
            @endif

            @if (session('error'))
                <x-ui.alert-banner tone="danger">{{ session('error') }}</x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="min-w-0 space-y-6 lg:col-span-2">
                    <x-ui.card title="Details" :subtitle="'Times shown in '.$timezone">
                        <div class="mb-4">@include('subscribers.partials.status')</div>
                        @if ($subscriber->block_reason)
                            <x-ui.alert-banner tone="danger" class="mb-4">Blocked: {{ $subscriber->block_reason }}</x-ui.alert-banner>
                        @endif
                        <dl class="grid gap-4 sm:grid-cols-2">
                            @foreach ($details as $label => $detail)
                                <div>
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                                    <dd class="mt-1 text-sm text-slate-900 break-words">{{ $detail ?: '—' }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @if ($links !== [])
                            <nav class="mt-6 flex flex-wrap gap-3 border-t border-slate-100 pt-4" aria-label="Related records">
                                @foreach ($links as $label => $href)
                                    <a href="{{ $href }}" class="macho-secondary-action">{{ $label }}</a>
                                @endforeach
                            </nav>
                        @endif
                    </x-ui.card>

                    @if ($profile['active'] !== null)
                        @include('subscribers.partials.profile')
                    @endif

                    @if ($binding !== null)
                        @include('subscribers.partials.binding')
                    @endif

                    <x-ui.table-shell title="Recent expiry changes">
                        @if ($extensions->isEmpty())
                            <p class="text-sm text-slate-500">No expiry changes yet.</p>
                        @else
                            <div class="macho-table macho-table-stacked">
                                <table class="w-full">
                                    <thead>
                                        <tr>
                                            <th>When</th>
                                            <th>Change</th>
                                            <th>New expiry</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($extensions as $extension)
                                            <tr>
                                                <td data-label="When" class="sm:whitespace-nowrap">
                                                    {{ $when($extension->created_at) }}
                                                    <div class="text-xs text-slate-500">{{ $extension->user?->name ?? 'System' }}</div>
                                                </td>
                                                <td data-label="Change">
                                                    {{ ucfirst($extension->reason->value) }}
                                                    @if ($extension->note)
                                                        <div class="whitespace-normal text-xs text-slate-500">{{ $extension->note }}</div>
                                                    @endif
                                                </td>
                                                <td data-label="New expiry" class="sm:whitespace-nowrap">{{ $when($extension->new_expires_at) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </x-ui.table-shell>
                </div>

                <div class="min-w-0 space-y-6">
                    @if ($credentials !== null)
                        <x-ui.card title="Credentials">
                            <dl class="space-y-3 text-sm">
                                <div>
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Username</dt>
                                    <dd class="mt-1 font-mono text-slate-900 break-all">{{ $subscriber->username }}</dd>
                                </div>
                                <div x-data="{ shown: false }">
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Password</dt>
                                    <dd class="mt-1 flex items-center gap-3">
                                        @if ($credentials['password'] === null)
                                            <span class="text-slate-500">No password set</span>
                                        @else
                                            <span class="font-mono text-slate-900 break-all" x-show="! shown">••••••••</span>
                                            <span class="font-mono text-slate-900 break-all" x-show="shown" style="display: none" data-credential>{{ $credentials['password'] }}</span>
                                            <button type="button" class="macho-inline-link text-xs" @click="shown = ! shown" x-text="shown ? 'Hide' : 'Show'">Show</button>
                                        @endif
                                    </dd>
                                </div>
                            </dl>
                        </x-ui.card>
                    @endif

                    @can('subscribers.update')
                        @include('subscribers.partials.lifecycle')
                    @endcan

                    @include('subscribers.partials.discount')

                    @if ($statementPeriod !== null)
                        @include('subscribers.partials.statement')
                    @endif

                    @can('subscribers.change_expiry')
                        @include('subscribers.partials.compensate')

                        <x-ui.card title="Change expiry" :subtitle="'Enter the time in '.$timezone">
                            <form method="POST" action="{{ route('subscribers.expiry', $subscriber) }}" class="space-y-4" x-data="{ none: @js((bool) old('no_expiry')) }">
                                @csrf
                                <div>
                                    <x-input-label for="expires_at" value="New expiry" />
                                    <x-text-input id="expires_at" name="expires_at" type="datetime-local" class="mt-1 block w-full disabled:opacity-50"
                                        :value="old('expires_at', $subscriber->expires_at?->setTimezone($timezone)->format('Y-m-d\TH:i'))"
                                        x-bind:disabled="none" x-bind:required="! none" />
                                    <x-input-error :messages="$errors->get('expires_at')" class="mt-2" />
                                </div>
                                <label class="flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" name="no_expiry" value="1" x-model="none" class="rounded border-slate-300">
                                    No expiry
                                </label>
                                <div>
                                    <x-input-label for="note" value="Reason" />
                                    <textarea id="note" name="note" rows="3" maxlength="255" required class="mt-1 block w-full">{{ old('note') }}</textarea>
                                    <x-input-error :messages="$errors->get('note')" class="mt-2" />
                                </div>
                                <x-primary-button>Update expiry</x-primary-button>
                            </form>
                        </x-ui.card>
                    @endcan
                </div>
            </div>

            @can('subscribers.delete')
                <x-ui.delete-panel :action="route('subscribers.destroy', $subscriber)" title="Delete subscriber"
                    message="Removes this subscriber and ends their access. Payments and service history are kept."
                    label="Delete subscriber" />
            @endcan
        </div>
    </div>
</x-app-layout>
