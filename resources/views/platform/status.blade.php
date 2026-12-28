@php
    $suspending = $action === 'suspend';
    $reason = is_string(old('reason')) ? old('reason') : '';
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Platform admin</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight break-words">{{ $suspending ? 'Suspend' : 'Restore' }} {{ $account->company_name }}</h2>
            <p class="mt-2 text-sm">
                @if ($suspending)
                    Staff in this workspace will lose access to the console until it is restored.
                @else
                    This workspace will return to its previous status: {{ $restoreStatus }}.
                @endif
            </p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @error('workspace')<x-ui.alert-banner tone="danger">{{ $message }}</x-ui.alert-banner>@enderror

            <x-ui.card title="Workspace">
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-slate-500">Slug</dt><dd class="font-bold break-all">{{ $account->slug ?: '—' }}</dd></div>
                    <div><dt class="text-slate-500">Owner email</dt><dd class="font-bold break-all">{{ $summary['owner_email'] ?? '—' }}</dd></div>
                    <div><dt class="text-slate-500">Status</dt><dd class="mt-1">@include('platform.partials.status', ['status' => $account->status])</dd></div>
                    <div><dt class="text-slate-500">Plan</dt><dd class="font-bold">{{ $summary['plan'] ?? 'No plan' }}</dd></div>
                    <div><dt class="text-slate-500">Subscribers</dt><dd class="font-bold">{{ number_format($summary['subscribers']) }}</dd></div>
                    <div><dt class="text-slate-500">Routers</dt><dd class="font-bold">{{ number_format($summary['routers']) }}</dd></div>
                    @if (! $suspending && filled($suspension?->context['reason'] ?? null))
                        <div class="sm:col-span-2"><dt class="text-slate-500">Suspension reason</dt><dd class="whitespace-pre-line break-words">{{ $suspension->context['reason'] }}</dd></div>
                    @endif
                </dl>
            </x-ui.card>

            <form method="POST" action="{{ route('platform.workspaces.'.$action, $account->id) }}">
                @csrf
                <x-ui.card :title="$suspending ? 'Reason for suspending' : 'Reason for restoring'" subtitle="The reason is recorded in this workspace's audit log, where its staff can read it.">
                    <x-input-label for="reason" value="Reason" />
                    <textarea id="reason" name="reason" rows="4" maxlength="{{ $maxReason }}" required class="mt-1 block w-full">{{ $reason }}</textarea>
                    <x-input-error :messages="$errors->get('reason')" class="mt-2" />

                    <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                        <button type="submit" class="{{ $suspending ? 'macho-danger-action' : 'macho-primary-action' }}">{{ $suspending ? 'Suspend workspace' : 'Restore workspace' }}</button>
                        <a href="{{ route('platform.index') }}" class="macho-secondary-action">Cancel</a>
                    </div>
                </x-ui.card>
            </form>
        </div>
    </div>
</x-app-layout>
