<nav class="flex flex-wrap gap-2" aria-label="Voucher views">
    @foreach (['vouchers.index' => 'Batches', 'vouchers.codes' => 'All vouchers'] as $name => $text)
        <a href="{{ route($name) }}" @if (request()->routeIs($name)) aria-current="page" @endif
           class="{{ request()->routeIs($name) ? 'macho-primary-action' : 'macho-secondary-action' }}">{{ $text }}</a>
    @endforeach
</nav>
