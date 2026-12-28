@if ($terms = $portal->terms())
    <details class="terms">
        <summary>Terms of service</summary>
        <div class="terms-text">{{ $terms }}</div>
    </details>
@endif
