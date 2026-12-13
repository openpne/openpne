@if ($logoUrl !== null)
    @if ($theme === null)
        <style>#Header h1{background:transparent url("{{ $logoUrl }}") no-repeat center/contain}</style>
    @else
        <style>.brand-logo{width:1.5em;height:1.5em;margin:-.25em .4em -.25em 0;object-fit:cover;vertical-align:middle}</style>
    @endif
@endif
