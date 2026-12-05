{{-- Outside the header and globalNav: skins and site CSS own those, and a fixed-width tab row would not take one more tab. --}}
@php($adminPanel = \Filament\Facades\Filament::getPanel('admin'))
@if (auth('member')->user()?->canAccessPanel($adminPanel))
<style>#adminBar{background:#f2f2f2;border-bottom:1px solid #ccc;line-height:24px}#adminBar p{margin:0 auto;width:950px;text-align:right}</style>
<nav id="adminBar" aria-label="{{ __('Admin panel') }}"><p><a href="{{ $adminPanel->getUrl() }}">{{ __('Admin panel') }}</a></p></nav>
@endif
