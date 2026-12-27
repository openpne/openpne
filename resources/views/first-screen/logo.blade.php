{{-- LogoPicture and BrandMark of components/brand-mark.tsx, at the size of the phone header. --}}
@php($class = 'size-8 rounded-md text-sm')
@if ($logo['square'])
<img src="{{ $logo['square']['url'] }}" alt="" class="shrink-0 object-cover {{ $class }} @if ($logo['square']['darkUrl'] !== null) dark:hidden @endif">
@if ($logo['square']['darkUrl'] !== null)<img src="{{ $logo['square']['darkUrl'] }}" alt="" class="shrink-0 object-cover {{ $class }} not-dark:hidden">@endif
@else
<span aria-hidden="true" class="inline-flex shrink-0 items-center justify-center bg-(--site-color) font-bold leading-none {{ $class }}" style="--site-color: {{ $logo['color'] }}; color: {{ \App\Support\BrandColor::readableForeground($logo['color']) }}">{{ \App\Support\Initial::of($name) }}</span>
@endif
