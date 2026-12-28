@use('App\Support\LayoutHook')
@use('App\Support\OperatorContent')
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    {{-- No viewport meta, like the OpenPNE 3 PC layout: a narrow screen scales the fixed-width skin instead of overflowing it. --}}
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Who the page was drawn for, which its scripts send with what they write (App\Http\Middleware\RefusePageOfAnotherMember). --}}
    @if ($pageMember = \App\Support\PageMember::id())
        <meta name="page-member" content="{{ $pageMember }}">
    @endif
    {{-- The site icon applies to both surfaces; the brand color and the Branding logo are Modern-only. --}}
    @include('partials.site-icons')
    <title>@yield('title') | {{ sns_title() ?: sns_name() }}</title>
    @php($classicTheme = classic_theme())
    {{-- Default skin, served statically. A theme replaces it and is linked last, after the module and
         custom CSS, as OpenPNE 3 stacked it. --}}
    @php($classicLogoUrl = classic_logo_url())
    @if ($classicTheme === null)
        <link rel="stylesheet" href="{{ versioned_asset('opSkinBasicPlugin/css/main.css') }}">
    @endif
    {{-- The page module's OpenPNE 3 plugin stylesheet, linked after the skin it overrides.
         $suppressPluginCss is for a screen rendered over a route it is not the screen of (the
         error page): the route's module would otherwise lend it a stylesheet it never had. --}}
    @php($pluginCssUrl = ($suppressPluginCss ?? false) ? null : classic_plugin_css_url())
    @if ($pluginCssUrl)
        <link rel="stylesheet" href="{{ $pluginCssUrl }}">
    @endif
    {{-- Plugin stylesheets a screen loads through an embedded component rather than its module's
         view.yml (OpenPNE 3 addStylesheet from the partial): pushed by the page, same cascade
         slot as the module link above. --}}
    @stack('pluginCss')
    {{-- Before the custom CSS, so a site that restyled the header logo there keeps its own. --}}
    @include('layouts.partials.classic-logo-style', ['logoUrl' => $classicLogoUrl, 'theme' => $classicTheme])
    {{-- Admin custom CSS, linked after the skin so it overrides it. --}}
    @if ($customCssUrl = classic_custom_css_url())
        <link rel="stylesheet" href="{{ $customCssUrl }}">
    @endif
    @if ($classicTheme !== null)
        @foreach ($classicTheme->stylesheetUrls() as $themeCssUrl)
            <link rel="stylesheet" href="{{ $themeCssUrl }}">
        @endforeach
    @endif
    {{-- The OpenPNE 3 skin has no visually-hidden class or new-tab notice rule, both of which the body
         HTML the server renders for both surfaces relies on (docs/internals/body-text.md, "Where a link opens"). --}}
    {{-- A baseline offset, unlike the themes' middle, ignores their 4px top margin, so one value centres a
         checkbox or radio on its caption under all four shipped skins. :where keeps it at element
         specificity, so a custom CSS rule naming a class or attribute still wins. The skins break words
         anywhere (word-break: break-all), which would split "(AI)" in a narrow cell. --}}
    <style>.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}[data-new-tab-notice]::before{content:' ' attr(data-new-tab-notice)}input:where([type=checkbox],[type=radio]){vertical-align:-0.125em}:where(.aiMark){white-space:nowrap}</style>
    @include('partials.markdown-body-style')
    {!! OperatorContent::jqueryScript() !!}
    {!! classic_html_slot('head') !!}
    {!! layout_hook(LayoutHook::ClassicHead) !!}
</head>
<body id="{{ $pageId ?? '' }}" class="{{ $pageClass ?? 'secure_page' }}">
@include('layouts.partials.admin-bar')
{{-- Operator HTML insertion just inside <body>, after the administrator's bar. --}}
{!! classic_html_slot('top2') !!}
<div id="Body">
{{-- Operator HTML insertion at the top of #Body. --}}
{!! classic_html_slot('top') !!}
    <div id="Container">
        @if ($classicTheme !== null)
        <div id="Header" class="navbar{{ classic_local_nav_type() === 'friend' ? ' navbar-inverse' : '' }}">
            <div id="HeaderContainer" class="navbar-inner">
                <div class="container">
                    @include('layouts.partials.theme-header')
                </div>
                {!! layout_hook(LayoutHook::ClassicHeaderEnd) !!}
            </div><!-- HeaderContainer -->
        </div><!-- Header -->
        @else
        <div id="Header">
            <div id="HeaderContainer">
                <h1 id="logo"><a href="{{ url('/') }}">{{ sns_name() }}</a></h1>
                @include('layouts.partials.notification-center')
                @include('layouts.partials.push-reconcile')
                @include('layouts.partials.global-nav')
                {{-- Operator banner shown above the content, by login state. --}}
                <div id="topBanner">{!! classic_top_banner() !!}</div>
                {!! layout_hook(LayoutHook::ClassicHeaderEnd) !!}
            </div><!-- HeaderContainer -->
        </div><!-- Header -->
        @endif

        <div id="Contents">
            <div id="ContentsContainer">
                @if ($classicTheme === null)
                {{-- The secondary nav bar (admin Navigation data, secure pages only): the
                     `default` set on own pages, the `friend` set when viewing another member.
                     See layouts.partials.local-nav. --}}
                <div id="localNav">
                    @include('layouts.partials.local-nav')
                </div>
                @endif

                {{-- Gadget pages (home/profile/login) pass the configured layout's letter; every
                     other Classic screen resolves it from the route-parity registry, defaulting
                     to layoutC. --}}
                @php($layout = $layout ?? classic_layout())
                <div id="Layout{{ $layout }}" class="Layout">
                    {!! layout_hook(LayoutHook::ClassicLayoutStart) !!}
                    {{-- OpenPNE 3's two flash slots, as its `alertBox` parts (`#flashError` /
                         `#flashNotice` are customization ids skins and customer CSS target). The
                         icon cell is decorative — the message text is what a screen reader gets,
                         through the role OpenPNE 3 had no equivalent of. --}}
                    @if (\App\Support\ReadOnlySite::declared())
                        <x-classic.parts id="readOnlyNotice" name="alertBox">
                            <table><tr><th><img src="{{ asset('images/icon_alert.gif') }}" alt=""></th><td role="status">{{ __('You can read everything, but nothing can be posted or saved just now. Try again later.') }}</td></tr></table>
                        </x-classic.parts>
                    @endif
                    @if (session('error'))
                        <x-classic.parts id="flashError" name="alertBox">
                            <table><tr><th><img src="{{ asset('images/icon_alert.gif') }}" alt=""></th><td role="alert">{{ session('error') }}</td></tr></table>
                        </x-classic.parts>
                    @endif
                    @if (session('status'))
                        <x-classic.parts id="flashNotice" name="alertBox">
                            <table><tr><th><img src="{{ asset('images/icon_alert.gif') }}" alt=""></th><td role="status">{{ session('status') }}</td></tr></table>
                        </x-classic.parts>
                    @endif

                    {{-- On every page, as the member has a day to answer and no mail tells them. --}}
                    @php($passwordAsked = auth('member')->check() ? \App\Features\PasswordHelp\PasswordHelpers::notice(auth('member')->user()) : null)
                    @if (($passwordAsked['kind'] ?? null) === 'asked')
                        <x-classic.parts id="passwordHelpNotice" name="box" :title="__('About your password')">
                            <div class="body">@include('partials.password-help-notice', ['notice' => $passwordAsked])</div>
                        </x-classic.parts>
                    @endif

                    {{-- @hasSection trims the content; a declared-but-empty top still draws the slot, as OpenPNE 3's has_slot did. --}}
                    @if (View::hasSection('top'))
                        <div id="Top">
                            @yield('top')
                        </div><!-- Top -->
                    @endif

                    @hasSection('sidemenu')
                        <div id="Left">
                            @yield('sidemenu')
                            {!! layout_hook(LayoutHook::ClassicLeftEnd) !!}
                        </div><!-- Left -->
                    @endif

                    <div id="Center" role="main">
                        @yield('content')
                        {!! layout_hook(LayoutHook::ClassicCenterEnd) !!}
                    </div><!-- Center -->

                    @hasSection('bottom')
                        <div id="Bottom">
                            @yield('bottom')
                        </div><!-- Bottom -->
                    @endif
                    {!! layout_hook(LayoutHook::ClassicLayoutEnd) !!}
                </div><!-- Layout -->

                @include('layouts.partials.side-banner')
            </div><!-- ContentsContainer -->
        </div><!-- Contents -->

        <div id="Footer">
            <div id="FooterContainer">
                {{-- OpenPNE 3 _footer.php: the two policy links lead, then the administrator's footer
                     chosen by the page's secure_page/insecure_page class. $classicFooterHtml stays a
                     per-request override seam. --}}
                @php($footerHtml = $classicFooterHtml ?? classic_footer_html(($pageClass ?? 'secure_page') !== 'insecure_page'))
                @if ($classicTheme !== null)
                    {{-- The theme plugin's _footer.php opens with this span, which a theme copied in may style. --}}
                    <span id="license"></span>
                @endif
                <p>
                    <a href="{{ route('policy.privacy') }}" target="_blank" rel="noopener">{{ __('Privacy policy') }}</a>
                    <a href="{{ route('policy.terms') }}" target="_blank" rel="noopener">{{ __('Terms of service') }}</a>
                    {{-- OpenPNE 3 printed the footer inside this <p>, which skins style; Markdown that is
                         more than one paragraph is block content and goes after it instead. --}}
                    @php($footerInline = \App\Support\OperatorContent::rawHtml() ? $footerHtml : \App\Support\OperatorContent::inlineParagraph($footerHtml))
                    {!! $footerInline !!}
                </p>
                @if ($footerInline === null)
                    {!! $footerHtml !!}
                @endif
                {!! layout_hook(LayoutHook::ClassicFooterEnd) !!}
            </div>
        </div><!-- Footer -->

        {!! classic_html_slot('bottom2') !!}
    </div><!-- Container -->
    {!! classic_html_slot('bottom') !!}
</div><!-- Body -->
{{-- On every page rather than beside the frames: rows that "more" adds later carry frames the first page may not have had. --}}
@if (app(\App\LinkCard\LinkCardSettings::class)->youtubeEmbedEnabled())
    @vite('resources/js/youtube-player-classic.ts')
@endif
@vite('resources/js/retry-images-classic.ts')
<script src="{{ versioned_asset('js/classic-submit-once.js') }}" defer></script>
<script src="{{ versioned_asset('js/classic-forget-writing.js') }}" defer></script>
@stack('scripts')
{!! layout_hook(LayoutHook::ClassicBodyEnd) !!}
</body>
</html>
