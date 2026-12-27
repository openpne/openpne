{{-- components/link-card.tsx; $beside leaves the room of its author's button. --}}
@php($link = \App\Support\LinkTarget::of($card['url']))
@php($wide = $card['layout'] === 'wide' && $card['fitSources'] !== [])
<a href="{{ $card['url'] }}"{!! $link->attributes() !!} class="mt-2 overflow-hidden rounded-lg border border-border no-underline {{ $wide ? 'block' : 'flex' }}">
    @if (! $wide && $card['imageUrl'])<img src="{{ $card['imageUrl'] }}" alt="" loading="lazy" class="w-24 shrink-0 self-stretch bg-muted object-cover sm:w-30">@endif
    <div class="min-w-0 p-3 {{ $wide ? '' : 'flex-1' }}">
        <p class="truncate text-xs text-muted-foreground {{ $beside }}">{{ $card['domain'] }}</p>
        <p class="mt-1 line-clamp-2 break-words text-foreground {{ $beside }}">{{ $card['title'] }}</p>
        @if ($card['description'])<p class="mt-1 text-sm break-words text-muted-foreground {{ $wide ? 'line-clamp-2' : 'line-clamp-1' }}">{{ $card['description'] }}</p>@endif
        @if ($wide)<img alt="" loading="lazy" sizes="min(24rem, 92vw)" @foreach (\App\Features\GroupTalk\TalkFirstScreen::fit($card['fitSources'], $card['imageWidth'], $card['imageHeight']) as $attribute => $value) {{ $attribute }}="{{ $value }}" @endforeach class="mt-2 block aspect-[1.91] w-full max-w-(--picture-max-w) rounded-md bg-muted object-cover" style="--picture-max-w: min(100%, 24rem, {{ $card['imageWidth'] === null ? '' : $card['imageWidth'].'px, ' }}calc(20rem * 1.91))">@endif
    </div>
</a>
