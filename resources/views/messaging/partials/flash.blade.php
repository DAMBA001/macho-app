@if (session('success'))
    <x-ui.alert-banner role="status">{{ session('success') }}</x-ui.alert-banner>
@endif

@if (session('error'))
    <x-ui.alert-banner tone="danger" role="alert">{{ session('error') }}</x-ui.alert-banner>
@endif
