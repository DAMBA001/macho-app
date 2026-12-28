@if ($holder)
    @if (! $holder->trashed() && auth()->user()->can('subscribers.view'))
        <a href="{{ route('subscribers.show', $holder) }}" class="macho-inline-link">{{ $holder->name }}</a>
    @else
        <span class="font-bold text-slate-950">{{ $holder->name }}</span>
    @endif
    <div class="text-xs text-slate-500">{{ $holder->account_number }}{{ $holder->trashed() ? ' · deleted' : '' }}</div>
@else
    <span class="text-slate-400">—</span>
@endif
