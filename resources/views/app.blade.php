@php
    // Raw mode has no policy: there an administrator's HTML may run any script.
    if (! \App\Support\OperatorContent::rawHtml()) {
        \App\Support\ScriptPolicy::open();
    }
    // The per-site brand color overrides --primary / --primary-foreground only, as an inline style so
    // it outranks both the :root and .dark declarations (and Vite's late-injected stylesheet in dev).
    // data-theme-color-light is read by lib/color-mode.ts, which owns the chrome color after hydration.
    $brandColor = brand_color();
    $brandForeground = $brandColor === null ? null : \App\Support\BrandColor::readableForeground($brandColor);
    $themeColor = $brandColor ?? \App\Support\BrandColor::DEFAULT;
    $firstScreen = \App\Support\FirstScreen::of($page);
@endphp
<!DOCTYPE html>
{{-- `member-ground` is AppShell's, there from the first paint: app.tsx draws every page but auth/ in that shell. --}}
<html{!! str_starts_with($page['component'], 'auth/') ? '' : ' class="member-ground"' !!} lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme-color-light="{{ $themeColor }}"@if (request()->is(\App\Admin\Look\LookScreen::PREVIEW_PATH)) data-look-preview @endif @if ($brandColor) style="--primary: {{ $brandColor }}; --primary-foreground: {{ $brandForeground }}"@endif>
<head>
    <meta charset="utf-8">
    {{-- viewport-fit=cover: without it iOS insets the viewport itself and reports 0 for every
         env(safe-area-inset-*), so the Modern chrome's safe-area padding would never apply. The
         chrome pads for the insets itself; Classic has no fixed bottom bar and keeps the default. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="xsrf-cookie" content="{{ \App\Http\Middleware\PreventRequestForgery::cookieName() }}">
    <meta name="theme-color" content="{{ $themeColor }}">
    @include('partials.site-icons')
    {{-- Apply the saved color mode before first paint so a dark-mode member never sees a light flash.
         lib/color-mode.ts keeps the class in sync after mount. --}}
    <script {!! \App\Support\ScriptPolicy::attribute() !!}>
        (function () {
            try {
                var p = localStorage.getItem('openpne-color-mode');
                if (p !== 'light' && p !== 'dark') p = 'system';
                if (p === 'dark' || (p === 'system' && matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    {{-- Shown when a script of the app could not be fetched, which would leave an empty page: an installed app has no reload button. --}}
    <style>#did-not-load { padding: 40vh 1.5rem 0; text-align: center; font-family: system-ui, sans-serif } #did-not-load[hidden], #app:not(:empty) ~ #did-not-load { display: none }</style>
    <script {!! \App\Support\ScriptPolicy::attribute() !!}>
        window.addEventListener('error', function (event) {
            var script = event.target;
            if (script instanceof HTMLScriptElement && script.src.indexOf('/build/') !== -1) {
                var show = function () {
                    var shown = document.getElementById('did-not-load');
                    var first = document.querySelector('[data-first-screen]');
                    if (first) {
                        // With the spaces around it: only an empty #app lets the message show.
                        first.parentNode.replaceChildren();
                    }
                    shown.hidden = false;
                    // The property, not a listener more: one missing file can fail several scripts.
                    shown.querySelector('a').onclick = function () { location.reload(); return false; };
                };
                document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', show) : show();
            }
        }, true);
    </script>
    <title inertia>{{ sns_title() ?: sns_name() }}</title>
    @viteReactRefresh
    {{-- The page module is an entry of its own so its chunks load in parallel with the app's;
         the app's later import() of the same URL reuses the instance. --}}
    @if ($firstScreen === null)
    @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
    @else
    @vite('resources/css/app.css')
    {{-- Not by halves while the document is still coming: it hangs from its foot, which comes last. --}}
    <style>#app:not(:has(+ *)) > [data-first-screen] { visibility: hidden }</style>
    {{-- They would share the line with the stylesheet the first screen waits for (docs/internals/first-screen.md). --}}
    <template id="scripts">@vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])</template>
    <script {!! \App\Support\ScriptPolicy::attribute() !!}>
        (function () {
            var held = [];
            var hold = function (event) { held.push(event); };
            // The browser drops what the service worker says before anyone listens (lib/notification-open.ts).
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.addEventListener('message', hold);
            }
            window.heldWorkerMessages = function () {
                navigator.serviceWorker.removeEventListener('message', hold);
                return held.splice(0);
            };
            window.startScripts = function () {
                var scripts = document.getElementById('scripts');
                if (scripts) {
                    scripts.remove();
                    document.head.append(document.importNode(scripts.content, true));
                }
            };
            // The first screen is a phone's.
            if (matchMedia('(min-width: 64rem)').matches) {
                startScripts();
            }
        })();
    </script>
    @endif
    {{-- After the build's stylesheet; the look editor replaces its content (lib/look-preview.ts). --}}
    <style id="site-look">{!! \App\Support\SiteLook::css() !!}</style>
    @inertiaHead
    @php($siteHead = \App\Support\OperatorContent::modernHead())
    {!! $siteHead !!}
    {!! layout_hook(\App\Support\LayoutHook::ModernHead) !!}
    {{-- What a link to the page shows where it is pasted (docs/internals/modern-frame.md, "A link pasted elsewhere"). --}}
    @if (preg_match('/\b(og|twitter):(title|image|description)\b/i', $siteHead) !== 1)
    @php($siteTitle = sns_title() ?: sns_name())
    <meta property="og:site_name" content="{{ sns_name() }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $page['props']['linkTitle'] ?? $siteTitle }}" data-site-title="{{ $siteTitle }}">
    <meta property="og:image" content="{{ app_icon_url(512) }}">
    <meta name="twitter:card" content="summary">
    @endif
</head>
{{-- dvh, not vh: 100vh would keep the document taller than the visible viewport on mobile. --}}
<body class="min-h-dvh bg-background font-sans text-foreground antialiased">
    @if ($firstScreen === null)
    @inertia
    @else
    <script data-page="app" type="application/json">{!! json_encode($page, JSON_HEX_TAG) !!}</script>
    <div id="app">{{ $firstScreen }}</div>
    <script {!! \App\Support\ScriptPolicy::attribute() !!}>
        // It opens at a comment, or where the member was reading, and not where the first screen does. The server is not told.
        if (location.hash || ((performance.getEntriesByType('navigation')[0] || {}).type || 'navigate') !== 'navigate') {
            document.getElementById('app').replaceChildren();
        }
        // Once it is painted, which a page in the background never is.
        document.hidden ? startScripts() : requestAnimationFrame(function () { setTimeout(startScripts); });
    </script>
    @endif
    <div id="did-not-load" role="alert" hidden>
        <p>{{ __('Could not load. Try again.') }}</p>
        <p><a href="" style="text-decoration: underline">{{ __('Reload') }}</a></p>
    </div>
    {!! \App\Support\OperatorContent::modernBodyEnd() !!}
    {!! layout_hook(\App\Support\LayoutHook::ModernBodyEnd) !!}
</body>
</html>
