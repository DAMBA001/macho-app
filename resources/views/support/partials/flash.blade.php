@if (session('success'))
    <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
@endif
@if (session('error'))
    <x-ui.alert-banner tone="danger">{{ session('error') }}</x-ui.alert-banner>
@endif
@foreach ($errors->getBags() as $bag)
    @if ($bag->any())
        <x-ui.alert-banner tone="danger">{{ $bag->first() }}</x-ui.alert-banner>
    @endif
@endforeach
