{{-- $config['bodyBottom'] is an HtmlString the home page adds, not a stored field: OpenPNE 3's `bodyBottom` customizations. --}}
@props(['config' => [], 'subject' => null, 'partId' => null])
@php
    // Theme packages style `#information_1 div:first-child` as the box's title, so a wrapper div inside the body would take it.
    $content = \App\Support\OperatorContent::render($config['value'] ?? null, $config['value_markdown'] ?? null);
    $inner = \App\Support\OperatorContent::unwrapped($content);
@endphp
<x-classic.parts :id="$partId" name="informationBox">
    <div @class(['body', 'sortHandle', 'markdownBody' => $inner !== null])>{!! $inner ?? $content !!}{{ $config['bodyBottom'] ?? '' }}</div>
</x-classic.parts>
