@if ($items->hasPages())
    <div class="pager">
        @if ($items->onFirstPage())<span></span>@else<a href="{{ $items->previousPageUrl() }}">Newer</a>@endif
        @if ($items->hasMorePages())<a href="{{ $items->nextPageUrl() }}">Older</a>@endif
    </div>
@endif
