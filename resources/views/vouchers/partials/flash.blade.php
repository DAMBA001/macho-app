@if (session('success'))
    <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
@endif
@if (session('error'))
    <x-ui.alert-banner tone="danger">{{ session('error') }}</x-ui.alert-banner>
@endif
@if ($errors->any() && empty($hideErrors))
    <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
@endif
