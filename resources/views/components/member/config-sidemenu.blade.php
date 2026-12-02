{{-- The settings categories, the current one rendered as plain text, the rest linked to
     ?category=. The privacy category is offered only while it has something to set (an age to
     gate, or a profile-page choice the policy allows), the diary category only while the unit is
     switched on, the AI category to a member the site offers them to or who already owns one, the
     recovery codes to a member holding a second factor, and the general category (the surface
     picker) only while both surfaces are served. --}}
@props(['current' => null, 'publicFlagAvailable' => null, 'aiAvailable' => null])
@php($publicFlagAvailable ??= \App\Features\Profile\ProfilePageVisibility::privacyCategoryAvailable())
@php($aiAvailable ??= app(\App\Features\AiAccount\AiAccountSettings::class)->availableTo(auth()->user()))
<x-classic.parts id="pageNav" name="pageNav">
    <ul>
        @foreach (\App\Features\Member\MemberConfigCategory::cases() as $category)
            @continue($category === \App\Features\Member\MemberConfigCategory::PublicFlag && ! $publicFlagAvailable)
            @continue($category === \App\Features\Member\MemberConfigCategory::Diary && ! \App\Support\Feature::Diary->enabled())
            @continue($category === \App\Features\Member\MemberConfigCategory::Ai && ! $aiAvailable)
            @continue($category === \App\Features\Member\MemberConfigCategory::General && ! \App\Support\SurfaceResolver::coexists())
            @continue($category === \App\Features\Member\MemberConfigCategory::RecoveryCodes && ! auth()->user()->holdsSecondFactor())
            <li @class(['current' => $current === $category])>
                @if ($current === $category)
                    {{ $category->caption() }}
                @else
                    <a href="{{ route('member.config', ['category' => $category->value]) }}">{{ $category->caption() }}</a>
                @endif
            </li>
        @endforeach
        @php($adminPanel = \Filament\Facades\Filament::getPanel('admin'))
        @if (auth()->user()->canAccessPanel($adminPanel))
            <li id="pageNav_admin"><a href="{{ $adminPanel->getUrl() }}">{{ __('Admin panel') }}</a></li>
        @endif
    </ul>
</x-classic.parts>
