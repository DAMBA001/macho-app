@if ($gateway === 'simulator')
    <x-ui.alert-banner tone="warning" data-simulator-notice>
        Mobile money payments are simulated. No real money moves. Numbers ending in {{ config('payments.simulator.failing_suffix') }} fail and all others are confirmed.
    </x-ui.alert-banner>
@elseif ($gateway === 'iotec')
    <x-ui.alert-banner tone="warning">Mobile money payments use the iOtec sandbox. No real money moves.</x-ui.alert-banner>
@elseif ($gateway === null)
    <x-ui.alert-banner tone="warning">
        No payment gateway is available, so only manual payments can be recorded.
        @can('integrations.manage')
            <a href="{{ route('payments.gateway.edit') }}" class="underline">Open gateway settings</a>
        @endcan
    </x-ui.alert-banner>
@endif
