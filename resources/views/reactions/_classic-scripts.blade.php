{{-- Included by a screen that draws x-classic.reactions for a signed-in member, never by a row or a
     fragment (a fragment's script would not run). --}}
@once
    @push('pluginCss')
        <link rel="stylesheet" href="{{ versioned_asset('css/classic-reactions.css') }}">
    @endpush
    <dialog class="reactionsDialog" data-reactions-dialog aria-labelledby="reactions-dialog-heading" data-open-label="{{ __('See who reacted') }}">
        <h3 id="reactions-dialog-heading">{{ __('Reactions') }}</h3>
        <div data-reactions-dialog-body></div>
        <form method="dialog"><button type="submit">{{ __('Close') }}</button></form>
    </dialog>
    <script src="{{ versioned_asset('js/classic-reactions.js') }}" defer></script>
@endonce
