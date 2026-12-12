{{-- Included by the screen, never by a row or a fragment: a fragment's script would not run. --}}
@once
    @push('pluginCss')
        <link rel="stylesheet" href="{{ versioned_asset('css/classic-reactions.css') }}">
    @endpush
    <script src="{{ versioned_asset('js/classic-reactions.js') }}" data-more-label="{{ __('and :count more') }}" defer></script>
@endonce
