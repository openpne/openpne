@php($siteIcon = app(\App\Files\SiteIcon::class)->faviconUrl())

<a href="{{ url('/') }}" class="op-member-site-link">
    @if ($siteIcon)
        <img src="{{ $siteIcon }}" alt="" class="op-member-site-link__icon">
    @endif
    <span>{{ __('Back to the site') }}</span>
</a>

@once
    <style>
        .op-member-site-link {
            display: inline-flex; align-items: center; gap: 0.375rem; flex-shrink: 0;
            padding: 0.375rem 0.625rem; border-radius: 0.5rem;
            font-size: 0.875rem; font-weight: 500; white-space: nowrap;
            color: var(--gray-700); text-decoration: none;
            box-shadow: inset 0 0 0 1px var(--gray-300); transition: background-color 0.15s;
        }
        .op-member-site-link:hover { background: var(--gray-50); }
        .op-member-site-link:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; }
        .op-member-site-link__icon { width: 1.25rem; height: 1.25rem; border-radius: 0.25rem; flex-shrink: 0; }

        /* Filament lets the user menu's wrapper shrink, and with one more item the avatar spills past the edge. */
        .fi-topbar-end > .fi-user-menu { flex-shrink: 0; }

        @media (max-width: 639px) {
            .op-member-site-link { padding: 0.25rem 0.5rem; font-size: 0.8125rem; }
            .op-member-site-link__icon { display: none; }
        }

        .dark .op-member-site-link { color: var(--gray-200); box-shadow: inset 0 0 0 1px var(--gray-700); }
        .dark .op-member-site-link:hover { background: rgb(255 255 255 / 0.05); }
        .dark .op-member-site-link:focus-visible { outline-color: var(--primary-400); }
    </style>
@endonce
