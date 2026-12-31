@props(['items'])

@if ($items->hasPages())
    <div {{ $attributes->merge(['class' => 'mt-6']) }}>
        {{ $items->onEachSide(1)->links() }}
    </div>
@endif
