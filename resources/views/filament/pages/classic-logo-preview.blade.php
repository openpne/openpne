@php
    $bars = $theme === null
        ? [['label' => null, 'inverse' => false, 'height' => 80]]
        : [['label' => __('Most pages'), 'inverse' => false, 'height' => 48], ['label' => __('Another member\'s pages'), 'inverse' => true, 'height' => 48]];
@endphp
<div style="display:flex;flex-direction:column;gap:.5rem" data-classic-logo-preview>
    @foreach ($bars as $bar)
        @if ($bar['label'] !== null)
            <p style="font-size:.875rem">{{ $bar['label'] }}</p>
        @endif
        {{-- Sandboxed srcdoc: the theme's stylesheets style only this bar, never the admin page. --}}
        <iframe
            sandbox=""
            title="{{ $bar['label'] === null ? __('Header preview') : __('Header preview: :page', ['page' => $bar['label']]) }}"
            style="display:block;width:100%;height:{{ $bar['height'] }}px;border:0"
            srcdoc="{{ view('filament.pages.classic-logo-bar', ['theme' => $theme, 'logoUrl' => $logoUrl, 'customCssUrl' => $customCssUrl, 'snsName' => $snsName, 'inverse' => $bar['inverse']])->render() }}"
        ></iframe>
    @endforeach
</div>
