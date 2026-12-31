@use('App\Services\Developer\WebhookEvents')
@php $showWebhook ??= true; @endphp
<div class="macho-table macho-table-stacked" data-deliveries>
    <table class="w-full">
        <thead>
            <tr>
                <th>Created</th>
                @if ($showWebhook)<th>Webhook</th>@endif
                <th>Event</th>
                <th>Status</th>
                <th>Attempts</th>
                <th>Response</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($deliveries as $delivery)
                <tr>
                    <td data-label="Created" class="whitespace-nowrap">{{ $delivery->created_at->setTimezone($timezone)->format('j M Y, H:i') }}</td>
                    @if ($showWebhook)
                        <td data-label="Webhook">
                            @if ($delivery->webhook)
                                <a href="{{ route('developer.webhooks.show', $delivery->webhook) }}" class="macho-inline-link">{{ $delivery->webhook->name }}</a>
                            @else
                                —
                            @endif
                        </td>
                    @endif
                    <td data-label="Event">
                        <div>{{ WebhookEvents::label($delivery->event) }}</div>
                        <div class="font-mono text-xs text-slate-500">{{ $delivery->event }}</div>
                    </td>
                    <td data-label="Status" class="whitespace-nowrap">@include('developer.partials.delivery-status', ['status' => $delivery->status])</td>
                    <td data-label="Attempts">{{ $delivery->attempts }}</td>
                    <td data-label="Response">
                        <div>{{ $delivery->response_status ? 'HTTP '.$delivery->response_status : '—' }}</div>
                        @if ($delivery->error)
                            <div class="text-xs text-slate-500">{{ $delivery->error }}</div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
