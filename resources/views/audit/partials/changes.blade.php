<div class="macho-table macho-table-stacked">
    <table class="w-full">
        <thead><tr><th>Field</th><th>Old value</th><th>New value</th></tr></thead>
        <tbody>
            @foreach ($changes as $change)
                <tr>
                    <td data-label="Field" class="font-bold text-slate-900">{{ $change['field'] }}</td>
                    <td data-label="Old value"><span class="whitespace-pre-wrap break-words">{{ $change['old'] ?? '—' }}</span></td>
                    <td data-label="New value"><span class="whitespace-pre-wrap break-words text-slate-950">{{ $change['new'] ?? '—' }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
