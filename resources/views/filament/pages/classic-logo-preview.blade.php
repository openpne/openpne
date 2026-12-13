@php
    $bars = $theme === null
        ? [['label' => null, 'inverse' => false, 'height' => 80]]
        : [['label' => __('Most pages'), 'inverse' => false, 'height' => 60], ['label' => __('Another member\'s pages'), 'inverse' => true, 'height' => 60]];
@endphp
<div class="flex flex-col gap-2" data-classic-logo-preview>
    @foreach ($bars as $bar)
        @if ($bar['label'] !== null)
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $bar['label'] }}</p>
        @endif
        {{-- Sandboxed srcdoc: the theme's stylesheets style only this bar, never the admin page. --}}
        <iframe
            sandbox=""
            title="{{ __('Header preview') }}"
            class="w-full rounded-lg ring-1 ring-gray-950/10 dark:ring-white/20"
            style="height: {{ $bar['height'] }}px"
            srcdoc="{{ view('filament.pages.classic-logo-bar', ['theme' => $theme, 'logoUrl' => $logoUrl, 'customCssUrl' => $customCssUrl, 'snsName' => $snsName, 'inverse' => $bar['inverse']])->render() }}"
        ></iframe>
    @endforeach
</div>
