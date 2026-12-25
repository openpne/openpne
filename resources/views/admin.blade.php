{{-- The admin screens served by Inertia. Nothing an operator or a package adds to the member pages is
     printed here: no head insert, no layout hook, no brand color.
     The key of the light or dark choice is as the browsers have it, and a package's page may read it (docs/internals/admin-navigation.md). --}}
@php(\App\Support\ScriptPolicy::open())
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-admin data-theme-color-light="#b45309" data-color-mode-key="filament:theme:mode">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="xsrf-cookie" content="{{ \App\Http\Middleware\PreventRequestForgery::cookieName() }}">
    <meta name="theme-color" content="#b45309">
    @include('partials.site-icons')
    <script {!! \App\Support\ScriptPolicy::attribute() !!}>
        (function () {
            try {
                var p = localStorage.getItem(document.documentElement.dataset.colorModeKey);
                if (p !== 'light' && p !== 'dark') p = 'system';
                if (p === 'dark' || (p === 'system' && matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    <title inertia>{{ sns_name() }} {{ __('Admin panel') }}</title>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/admin.tsx'])
    @inertiaHead
</head>
<body class="min-h-dvh bg-background font-sans text-foreground antialiased">
    @inertia
</body>
</html>
