@php
    $emailChosen = $errors->any() ? array_map('intval', (array) old('email', [])) : array_keys(array_filter($chosen, fn ($c) => $c['email']));
    $smsChosen = $errors->any() ? array_map('intval', (array) old('sms', [])) : array_keys(array_filter($chosen, fn ($c) => $c['sms']));
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('network.partials.header', [
            'eyebrow' => 'Network',
            'title' => 'Router alerts',
            'subtitle' => 'Choose who hears when a router goes offline and when it comes back.',
            'back' => route('routers.index'),
            'backLabel' => 'All routers',
        ])
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('network.partials.flash')

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <x-ui.table-shell title="Recipients" subtitle="Active staff who can view routers. A router sends at most one outage alert every {{ $cooldown }} minutes.">
                <form method="POST" action="{{ route('routers.alerts.update') }}">
                    @csrf
                    @method('PUT')
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full text-sm">
                            <thead>
                                <tr>
                                    <th>Staff member</th>
                                    <th>Email</th>
                                    <th>SMS</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($staff as $member)
                                    <tr>
                                        <td data-label="Staff member">
                                            <span class="font-semibold text-slate-900">{{ $member->name }}</span>
                                            <span class="mt-1 block"><x-ui.role-badge :role="$member->role" /></span>
                                        </td>
                                        <td data-label="Email">
                                            <label class="flex items-center gap-2">
                                                <input type="checkbox" name="email[]" value="{{ $member->id }}" class="rounded border-slate-300" @checked(in_array($member->id, $emailChosen, true))>
                                                <span class="break-all">{{ $member->email }}</span>
                                            </label>
                                        </td>
                                        <td data-label="SMS">
                                            @if ($phones[$member->id])
                                                <label class="flex items-center gap-2">
                                                    <input type="checkbox" name="sms[]" value="{{ $member->id }}" class="rounded border-slate-300" @checked(in_array($member->id, $smsChosen, true))>
                                                    <span>{{ $phones[$member->id] }}</span>
                                                </label>
                                            @else
                                                <span class="text-slate-500">No valid phone number</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-primary-button class="mt-4">Save recipients</x-primary-button>
                </form>
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
