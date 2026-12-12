@if (($note ?? null) !== null && $note !== '')
    <p class="note">{!! nl2br(e($note)) !!}</p>
@endif
