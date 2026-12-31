@if ($subscriber)
    @if (! $subscriber->trashed() && auth()->user()->can('subscribers.view'))
        <a href="{{ route('subscribers.show', $subscriber) }}" class="macho-inline-link">{{ $subscriber->name }}</a>
    @else
        <span class="font-bold text-slate-950">{{ $subscriber->name }}{{ $subscriber->trashed() ? ' (deleted)' : '' }}</span>
    @endif
    <div class="text-xs text-slate-500">{{ $subscriber->account_number }}</div>
@else
    <span class="text-slate-500">—</span>
@endif
