@php
    $peak = max(1, ...($rows === [] ? [0] : array_map(fn ($row) => $row['total']->minor, $rows)));
@endphp
<x-ui.table-shell :title="$title" :subtitle="$subtitle" data-report="{{ $name }}">
    @if ($rows === [])
        <x-ui.empty-state :label="$title" :title="$empty" message="Payments received in this date range will appear here." />
    @else
        <div class="macho-table macho-table-stacked">
            <table class="w-full">
                <thead>
                    <tr>
                        <th>{{ $heading }}</th>
                        <th style="text-align: right">Payments</th>
                        <th style="text-align: right">Revenue</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td data-label="{{ $heading }}">
                                <div class="min-w-0 w-full">
                                    <span class="font-semibold text-slate-900">{{ $row['name'] ?? $row['label'] }}</span>
                                    @if ($row['archived'] ?? false)
                                        <span class="ml-1 text-xs text-slate-500">(archived)</span>
                                    @endif
                                    <div class="mt-1.5 h-1.5 w-full rounded-full bg-slate-100" aria-hidden="true">
                                        <div class="h-1.5 rounded-full bg-cyan-500" style="width: {{ round(max(0, $row['total']->minor) / $peak * 100, 1) }}%"></div>
                                    </div>
                                </div>
                            </td>
                            <td data-label="Payments" class="text-right">{{ number_format($row['payments']) }}</td>
                            <td data-label="Revenue" class="whitespace-nowrap text-right font-semibold {{ $row['total']->minor < 0 ? 'text-red-600' : '' }}">{{ $row['total']->format() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-ui.table-shell>
