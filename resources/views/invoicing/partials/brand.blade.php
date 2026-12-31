<div class="flex flex-col gap-4 border-t-4 pt-6 sm:flex-row sm:items-start sm:justify-between" style="border-top-color: {{ $brand['color'] }}">
    <div class="flex min-w-0 items-start gap-3">
        @if ($brand['logo'])
            <img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }} logo" class="h-12 w-12 shrink-0 rounded-lg object-contain">
        @endif
        <div class="min-w-0">
            <p class="text-lg font-black text-slate-950 break-words">{{ $brand['name'] }}</p>
            @foreach ($brand['contact'] as $line)
                <p class="text-xs text-slate-500 break-words">{{ $line }}</p>
            @endforeach
        </div>
    </div>
    <div class="min-w-0 sm:text-right">
        <p class="text-xs font-black uppercase tracking-widest text-slate-500">{{ $title }}</p>
        <p class="mt-1 font-bold text-slate-950 break-all">{{ $number }}</p>
    </div>
</div>
