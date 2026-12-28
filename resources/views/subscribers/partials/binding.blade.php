@php
    $latest = $binding['operations']->first();
    $busy = $binding['operations']->contains(fn ($operation) => in_array($operation->status->value, ['queued', 'running'], true));
@endphp

<x-ui.card title="Router binding" subtitle="The binding is on the router while this subscriber has access">
    @unless ($binding['managed'])
        <x-ui.alert-banner tone="warning" class="mb-4">This router has no managed connection, so binding changes cannot reach it.</x-ui.alert-banner>
    @endunless

    @if ($binding['operations']->isEmpty())
        <p class="text-sm text-slate-500">Nothing has been sent to the router yet. The binding is pushed once access starts.</p>
    @else
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($binding['operations'] as $operation)
                <li class="py-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="font-semibold">{{ $operation->operation === \App\Services\Subscribers\BindingManager::PUSH ? 'Push binding' : 'Remove binding' }}</span>
                        <x-ui.status-badge :status="match ($operation->status->value) { 'succeeded' => 'success', 'failed' => 'failed', default => 'pending' }">{{ ucfirst($operation->status->value) }}</x-ui.status-badge>
                        <span class="text-xs text-slate-500">{{ $operation->router?->name }} · {{ $when($operation->created_at) }}</span>
                    </div>
                    @foreach ($operation->result['steps'] ?? [] as $step)
                        <p class="mt-1 text-slate-600">{{ $step }}</p>
                    @endforeach
                    @if ($operation->error)
                        <p class="mt-1 text-red-700">{{ $operation->error }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @can('subscribers.update')
        @if ($binding['managed'] && ! $busy)
            <form method="POST" action="{{ route('subscribers.binding', $subscriber) }}" class="mt-4">
                @csrf
                <x-secondary-button type="submit">{{ $latest?->status->value === 'failed' ? 'Retry binding update' : 'Sync binding now' }}</x-secondary-button>
            </form>
        @endif
    @endcan
</x-ui.card>
