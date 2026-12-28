@if (session('success'))
    <x-ui.alert-banner tone="success" class="mb-5" role="status">{{ session('success') }}</x-ui.alert-banner>
@endif

@if (session('error'))
    <x-ui.alert-banner tone="danger" class="mb-5" role="alert">{{ session('error') }}</x-ui.alert-banner>
@endif
