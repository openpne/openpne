{{-- Included by the screen, never by a row or a fragment: a fragment's script would not run. --}}
@once
    @push('pluginCss')
        <link rel="stylesheet" href="{{ versioned_asset('css/classic-reactions.css') }}">
    @endpush
    @vite('resources/js/reaction-effects-classic.ts')
    <script src="{{ versioned_asset('js/classic-reactions.js') }}" defer
            data-more-label="{{ __('and :count more') }}"
            data-reactions-label="{{ __('Reactions') }}"
            data-close-label="{{ __('Close') }}"
            data-ai-label="{{ __('AI') }}"
            data-profile-url="{{ route('member.profile.show', ['member' => '__member__']) }}"
            data-no-image="{{ asset('images/no_image.gif') }}"></script>
@endonce
