<x-ui.table-shell title="Availability history" subtitle="When this router went offline and came back online.">
    @if ($history->isEmpty())
        <p class="text-sm text-slate-500">No availability changes recorded yet.</p>
    @else
        <div class="macho-table macho-table-stacked">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th>Change</th>
                        <th>When</th>
                        <th>Lasted</th>
                        <th>Alert</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $entry)
                        @php $event = $entry['event']; @endphp
                        <tr>
                            <td data-label="Change">
                                <x-ui.status-badge :status="$event->status->value" />
                                @if ($event->reason)
                                    <span class="mt-1 block text-xs text-slate-500">{{ $event->reason }}</span>
                                @endif
                            </td>
                            <td data-label="When">{{ $time($event->occurred_at) }}</td>
                            <td data-label="Lasted">
                                @if ($entry['current'])
                                    {{ \App\Services\Network\RouterHealth::duration($entry['seconds']) }} so far
                                @elseif ($entry['ended'])
                                    {{ \App\Services\Network\RouterHealth::duration($entry['seconds']) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td data-label="Alert">
                                @switch($event->alert_status)
                                    @case('sent')
                                        Sent ({{ $event->alert_result['email'] ?? 0 }} email, {{ $event->alert_result['sms'] ?? 0 }} SMS)
                                        @break
                                    @case('queued')
                                        Sending
                                        @break
                                    @case('suppressed')
                                        Held back while flapping
                                        @break
                                    @default
                                        —
                                @endswitch
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @can('routers.manage')
        <p class="mt-4 text-sm"><a href="{{ route('routers.alerts') }}" class="macho-inline-link">Choose alert recipients</a></p>
    @endcan
</x-ui.table-shell>
