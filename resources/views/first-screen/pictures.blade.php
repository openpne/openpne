{{-- The `boxed` arrangements of components/image-grid.tsx. An animated picture starts to move with the scripts. --}}
@if (count($images) === 1)
@php($image = $images[0])
<span class="block aspect-(--picture-ratio) w-full max-w-(--picture-max-w) overflow-hidden rounded-lg {{ $class }}" style="--picture-ratio: {{ $image['width'] }} / {{ $image['height'] }}; --picture-max-w: min(100%, 24rem, {{ $image['width'] }}px, calc(20rem * ({{ $image['width'] }} / {{ $image['height'] }})))"><img alt="" sizes="min(24rem, 92vw)" @foreach (\App\Features\GroupTalk\TalkFirstScreen::fit($image['fitSources'], $image['width'], $image['height']) as $attribute => $value) {{ $attribute }}="{{ $value }}" @endforeach width="{{ $image['width'] }}" height="{{ $image['height'] }}" loading="lazy" class="h-full w-full object-cover"></span>
@else
@php($three = count($images) === 3)
@php($wrapped = count($images) > 3)
<ul class="grid w-full max-w-[24rem] grid-cols-2 gap-0.5 overflow-hidden rounded-lg {{ $wrapped ? '' : 'aspect-[3/2]' }} {{ $three ? 'grid-rows-2' : '' }} {{ $class }}">
    @foreach ($images as $image)
    @php($ladder = $image['cropSources'][! $wrapped && (! $three || $loop->first) ? 'tall' : 'wide'] ?? [])
    <li class="{{ $three && $loop->first ? 'row-span-2' : '' }} {{ $wrapped ? 'aspect-[3/2]' : '' }}"><img alt="" sizes="12rem" src="{{ $ladder[0]['url'] ?? $image['fitSources'][intdiv(count($image['fitSources']), 2)]['url'] ?? '' }}" srcset="{{ implode(', ', array_map(fn (array $source): string => $source['url'].' '.$source['width'].'w', $ladder)) }}" loading="lazy" class="h-full w-full object-cover"></li>
    @endforeach
</ul>
@endif
