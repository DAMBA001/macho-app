@if ($provider['provider'] === \App\Services\Messaging\SimulatorGateway::KEY)
    <x-ui.alert-banner tone="warning" data-sms-mode="simulator">
        <strong>Simulated SMS.</strong> No SMS provider credentials are set, so messages are recorded here and not sent to phones.
    </x-ui.alert-banner>
@elseif ($provider['provider'] === null)
    <x-ui.alert-banner tone="danger" data-sms-mode="off">
        <strong>SMS is not being sent.</strong> {{ $provider['reason'] }}
    </x-ui.alert-banner>
@else
    <x-ui.alert-banner data-sms-mode="{{ $provider['provider'] }}">
        Sending with <strong>{{ $provider['label'] }}</strong>{{ $provider['source'] === 'environment' ? " using the server's credentials" : '' }}.
    </x-ui.alert-banner>
@endif
