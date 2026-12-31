{{-- The settings categories, the current one rendered as plain text, the rest linked to
     ?category=. The privacy category is offered only while it has something to set (an age to
     gate, or a profile-page choice the policy allows), the access block category while the unit is
     switched on or the member has a block to lift, the diary category only while the unit is
     switched on, the AI category while an AI can sign in to the site, or to a member with AI accounts or
     connections to look after, the password unless only identity providers sign members in, the password reset code to a member who has one or whom no mail reaches, the external accounts while a provider is set or the member has one connected, the recovery codes to a member holding a second factor, and the general category (the surface
     picker) only while both surfaces are served. --}}
@props(['current' => null, 'publicFlagAvailable' => null, 'aiAvailable' => null])
@php($publicFlagAvailable ??= \App\Features\Profile\ProfilePageVisibility::privacyCategoryAvailable())
@php($aiAvailable ??= \App\Mcp\OAuth\ConnectGuide::categoryOfferedTo(auth()->user()))
<x-classic.parts id="pageNav" name="pageNav">
    <ul>
        @foreach (\App\Features\Member\MemberConfigCategory::cases() as $category)
            @continue($category === \App\Features\Member\MemberConfigCategory::PublicFlag && ! $publicFlagAvailable)
            @continue($category === \App\Features\Member\MemberConfigCategory::AccessBlock && ! \App\Features\Block\BlockLookup::listOfferedTo(auth()->user()))
            @continue($category === \App\Features\Member\MemberConfigCategory::Diary && ! \App\Support\Feature::Diary->enabled())
            @continue($category === \App\Features\Member\MemberConfigCategory::Ai && ! $aiAvailable)
            @continue($category === \App\Features\Member\MemberConfigCategory::General && ! \App\Support\SurfaceResolver::coexists())
            @continue($category === \App\Features\Member\MemberConfigCategory::Password && \App\Auth\External\ExternalSignInOnly::inForce())
            @continue($category === \App\Features\Member\MemberConfigCategory::PasswordHelp && ! \App\Features\PasswordHelp\PasswordHelp::hasPage(auth()->user()))
            @continue($category === \App\Features\Member\MemberConfigCategory::ExternalAccounts && ! \App\Features\Member\ExternalAccounts::hasPage(auth()->user()))
            @continue($category === \App\Features\Member\MemberConfigCategory::RecoveryCodes && ! auth()->user()->holdsSecondFactor())
            <li @class(['current' => $current === $category])>
                @if ($current === $category)
                    {{ $category->caption() }}
                @else
                    <a href="{{ route('member.config', ['category' => $category->value]) }}">{{ $category->caption() }}</a>
                @endif
            </li>
        @endforeach
        @php($canAccessAdmin = auth()->user()->canAccessAdmin())
        {{-- GET only: showing the bar returns to the page the form is on, which for a page drawn in reply to a POST is another page. --}}
        @php($barHidden = $canAccessAdmin && request()->isMethod('GET') && auth()->user()->classicAdminBar() === \App\Support\ClassicAdminBar::Hidden)
        @if ($canAccessAdmin)
            <li id="pageNav_admin"><a href="{{ url('/admin') }}">{{ __('Admin panel') }}</a></li>
            @if ($barHidden)
                <li id="pageNav_adminBar"><button type="submit" form="pageNav_adminBarForm">{{ __('Show the admin bar') }}</button></li>
            @endif
        @endif
    </ul>
    @if ($barHidden)
        {{-- Outside the list, which may hold only items; the row's button submits it through form=. --}}
        <form id="pageNav_adminBarForm" method="post" action="{{ route('member.config.admin_bar.show') }}" hidden>@csrf<x-classic.return-field /></form>
        <style>#pageNav_adminBar button{all:unset;cursor:pointer;text-decoration:underline}#pageNav_adminBar button:focus-visible{outline:auto}</style>
        <script src="{{ versioned_asset('js/classic-admin-bar.js') }}" defer></script>
    @endif
</x-classic.parts>
