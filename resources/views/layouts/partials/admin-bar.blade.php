{{-- Each element is reset with `all: initial` so a skin's or the operator's ordinary rules do not restyle it, which
     also cuts inheritance: font, colour and cursor are passed down by hand. --}}
@php($adminPanel = \Filament\Facades\Filament::getPanel('admin'))
@php($viewer = auth('member')->user())
{{-- Only on a GET page: the controller returns to the page the form is on, which for a page drawn in reply to a POST is
     not the page the administrator saw. --}}
@if (request()->isMethod('GET') && $viewer?->canAccessPanel($adminPanel) && $viewer->classicAdminBar() === \App\Support\ClassicAdminBar::Shown)
<nav id="opAdminBar" aria-label="{{ __('Admin bar') }}">
    <div class="op-admin-bar__inner">
        <a class="op-admin-bar__link" href="{{ $adminPanel->getUrl() }}">
            <svg class="op-admin-bar__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
            <span class="op-admin-bar__label">{{ __('Admin panel') }}</span>
        </a>
        <form class="op-admin-bar__hide" method="post" action="{{ route('member.config.admin_bar.hide') }}">
            @csrf
            <x-classic.return-field />
            <button type="submit" class="op-admin-bar__hide-btn">{{ __('Hide this bar') }}</button>
        </form>
    </div>
</nav>
<script src="{{ versioned_asset('js/classic-admin-bar.js') }}" defer></script>
<style>
    #opAdminBar, #opAdminBar .op-admin-bar__inner, #opAdminBar .op-admin-bar__link, #opAdminBar .op-admin-bar__label, #opAdminBar .op-admin-bar__icon, #opAdminBar .op-admin-bar__hide, #opAdminBar .op-admin-bar__hide-btn { all: initial; }
    /* --k scales the bar up on a phone, which draws this page (no viewport meta) at about 980px and shrinks it. */
    #opAdminBar {
        --k: 1; --h: 36px; --fs: 13px; --ic: 16px; --pad: 10px;
        display: block; position: absolute; top: 0; left: 0; right: 0; z-index: 2147483000;
        height: calc(var(--k) * var(--h)); overflow: clip; background: #1d1d1f; color: #fff;
        font-family: system-ui, -apple-system, "Hiragino Sans", "Hiragino Kaku Gothic ProN", "Noto Sans JP", "Noto Sans CJK JP", Meiryo, sans-serif;
    }
    /* Until classic-admin-bar.js reads the logo's position, the bar starts at the default skin's 950px frame. */
    #opAdminBar .op-admin-bar__inner { display: flex; align-items: stretch; box-sizing: border-box; height: 100%; max-width: 950px; margin: 0 auto; color: inherit; font: inherit; }
    #opAdminBar[data-aligned] .op-admin-bar__inner { max-width: none; margin: 0; padding-left: var(--x); padding-right: var(--x); }
    #opAdminBar .op-admin-bar__link {
        display: inline-flex; align-items: center; gap: calc(var(--k) * 6px); box-sizing: border-box;
        margin-left: calc(var(--k) * var(--pad) * -1); padding: 0 calc(var(--k) * var(--pad)); color: #fff; cursor: pointer; text-decoration: none;
        font: inherit; font-size: calc(var(--k) * var(--fs)); font-weight: 600; line-height: 1;
    }
    #opAdminBar .op-admin-bar__link:hover { background: rgb(255 255 255 / 0.14); }
    #opAdminBar .op-admin-bar__label { color: inherit; cursor: inherit; font: inherit; white-space: nowrap; }
    #opAdminBar .op-admin-bar__icon {
        display: block; flex-shrink: 0; color: inherit; cursor: inherit; width: calc(var(--k) * var(--ic)); height: calc(var(--k) * var(--ic));
        fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round;
    }
    #opAdminBar .op-admin-bar__hide { display: flex; color: inherit; font: inherit; margin-left: auto; margin-right: calc(var(--k) * var(--pad) * -1); }
    #opAdminBar .op-admin-bar__hide-btn {
        display: inline-flex; align-items: center; box-sizing: border-box; padding: 0 calc(var(--k) * var(--pad)); cursor: pointer;
        color: rgb(255 255 255 / 0.72); font: inherit; font-size: calc(var(--k) * var(--fs)); font-weight: 400; line-height: 1; white-space: nowrap;
    }
    #opAdminBar .op-admin-bar__hide-btn:hover { background: rgb(255 255 255 / 0.14); color: #fff; }
    #opAdminBar .op-admin-bar__link:focus-visible, #opAdminBar .op-admin-bar__hide-btn:focus-visible { outline: calc(var(--k) * 2px) solid #fff; outline-offset: calc(var(--k) * -3px); }
    /* The page moves down as a whole, so backgrounds a skin anchors to body or the root move with it. */
    html { margin-top: calc(var(--op-admin-bar-k, 1) * var(--op-admin-bar-h, 36px)) !important; }
    @media (max-device-width: 599px) {
        #opAdminBar { --k: 2.5; --h: 44px; --fs: 14px; --ic: 18px; }
        html { --op-admin-bar-k: 2.5; --op-admin-bar-h: 44px; }
    }
</style>
@endif
