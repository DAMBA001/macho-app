@php
    $values = array_column($series, 'value');
    $high = max(0, ...($values ?: [0]));
    $low = min(0, ...($values ?: [0]));
    $span = max(1, $high - $low);
    $width = 600;
    $height = 180;
    $slot = $width / max(1, count($series));
    $barWidth = max(1, min(48, $slot * 0.7));
    $baseline = $height * $high / $span;
    $format = $format ?? fn (int $value) => number_format($value);
    $count = count($series);
    $ticks = array_values(array_unique([0, intdiv(max(0, $count - 1), 2), max(0, $count - 1)]));
@endphp

<figure data-chart="{{ $name }}">
@if ($high === 0 && $low === 0)
    <x-ui.empty-state :label="$label" title="No activity" message="Nothing was recorded in this date range." />
@else
    <div class="flex justify-between text-xs text-slate-500">
        <span>{{ $format($high) }}</span>
        @if ($low < 0)<span class="text-red-600">Lowest {{ $format($low) }}</span>@endif
    </div>
    <svg viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" class="mt-2 h-44 w-full border-y border-slate-100" role="img" aria-label="{{ $label }}">
        <line x1="0" x2="{{ $width }}" y1="{{ round($baseline, 2) }}" y2="{{ round($baseline, 2) }}" stroke="#cbd5e1" stroke-width="1" vector-effect="non-scaling-stroke" />
        @foreach ($series as $index => $point)
            @php
                $size = abs($point['value']) / $span * $height;
                $x = $index * $slot + ($slot - $barWidth) / 2;
                $y = $point['value'] >= 0 ? $baseline - $size : $baseline;
            @endphp
            <g>
                <title>{{ $point['label'] }}: {{ $format($point['value']) }}</title>
                <rect x="{{ round($index * $slot, 2) }}" y="0" width="{{ round($slot, 2) }}" height="{{ $height }}" fill="transparent" />
                @if ($point['value'] !== 0)
                    <rect x="{{ round($x, 2) }}" y="{{ round($y, 2) }}" width="{{ round($barWidth, 2) }}" height="{{ round(max(1, $size), 2) }}"
                        fill="{{ $point['value'] < 0 ? '#ef4444' : $color }}" />
                @endif
            </g>
        @endforeach
    </svg>
    <div class="mt-2 flex justify-between text-xs text-slate-500">
        @foreach ($ticks as $tick)
            @isset($series[$tick])<span>{{ $series[$tick]['label'] }}</span>@endisset
        @endforeach
    </div>
    <details class="mt-3 text-sm">
        <summary class="macho-inline-link cursor-pointer text-xs">Show values</summary>
        <dl class="mt-2 max-h-56 overflow-y-auto divide-y divide-slate-100">
            @foreach ($series as $point)
                <div class="flex justify-between gap-4 py-1.5">
                    <dt class="text-slate-600">{{ $point['label'] }}</dt>
                    <dd class="font-semibold text-slate-900">{{ $format($point['value']) }}</dd>
                </div>
            @endforeach
        </dl>
    </details>
@endif
</figure>
