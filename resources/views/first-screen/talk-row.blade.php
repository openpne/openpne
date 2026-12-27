{{-- pages/group/talk/message-row.tsx with what stands above it (components/chat-separators.tsx), without its controls. --}}
@php($withdrawn = __('%Withdrawn_member%'))
@php($hasBody = trim($message['body']) !== '')
@if ($day !== null)
<li class="px-4 py-4 sm:px-5"><div class="flex items-center gap-3"><span aria-hidden="true" class="h-px flex-1 bg-border"></span><time datetime="{{ $at->format('Y-m-d') }}" class="rounded-full bg-muted px-3 py-0.5 text-xs text-muted-foreground">{{ $day }}</time><span aria-hidden="true" class="h-px flex-1 bg-border"></span></div></li>
@endif
@if ($unread)
<li class="px-4 pb-4 sm:px-5 {{ $day === null ? 'pt-4' : 'pt-0' }}"><div class="flex items-center gap-3"><span aria-hidden="true" class="h-px flex-1 bg-selected/50"></span><span class="text-xs text-selected">{{ __('Unread from here') }}</span><span aria-hidden="true" class="h-px flex-1 bg-selected/50"></span></div></li>
@endif
<li data-first-row="{{ $message['id'] }}" class="px-4 py-1 sm:px-5 {{ ! $grouped && $day === null && ! $unread ? 'mt-3' : '' }}">
    <div class="grid grid-cols-[2.5rem_1fr] gap-x-2">
        @if ($reference !== null)
        <div class="col-span-2 col-start-1 row-start-1 min-w-0">
            <div class="mb-1 flex w-full items-stretch gap-2 text-xs text-muted-foreground">
                <span aria-hidden="true" class="relative w-10 shrink-0"><span class="absolute top-1/2 right-0 -bottom-1 left-1/2 rounded-tl-md border-t-2 border-l-2 border-muted-foreground/40"></span></span>
                @if ($reference['deleted'])
                <span class="flex items-center italic">{{ __('Deleted message') }}</span>
                @else
                <span class="flex min-w-0 flex-1 items-center gap-1.5">
                    <span class="min-w-0 truncate">{{ $reference['author']['name'] ?? $withdrawn }}</span>
                    @if ($reference['author']['isAi'] ?? false)<span class="shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{{ __('AI') }}</span>@endif
                    @if ($reference['thumbnailUrl'] !== null)<img src="{{ $reference['thumbnailUrl'] }}" alt="" class="size-5 shrink-0 rounded object-cover">@endif
                    <span class="min-w-0 shrink-[999] truncate">{{ $reference['excerpt'] }}</span>
                </span>
                @endif
            </div>
        </div>
        @endif
        <div class="col-start-1 row-start-2">
            @if (! $grouped)
            <span aria-hidden="true" class="relative inline-flex shrink-0">
                @if ($author === null)
                <span class="inline-block size-10 shrink-0 rounded-full bg-muted"></span>
                @elseif ($author['imageUrl'] !== null)
                <img src="{{ $author['imageUrl'] }}" alt="" class="size-10 shrink-0 rounded-full object-cover">
                @elseif ($author['avatarColor'] !== null)
                <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-(--badge-color) text-sm leading-none font-bold" style="--badge-color: {{ $author['avatarColor'] }}; color: {{ \App\Support\BrandColor::readableForeground($author['avatarColor']) }}">{{ \App\Support\Initial::of($author['name']) }}</span>
                @else
                <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-initials text-sm leading-none font-bold text-initials-foreground">{{ \App\Support\Initial::of($author['name']) }}</span>
                @endif
                @if ($author['isAi'] ?? false)<span class="absolute -right-0.5 -bottom-0.5 rounded-sm bg-muted px-[3px] text-[8px] leading-[1.4] text-muted-foreground ring-1 ring-background">{{ __('AI') }}</span>@endif
            </span>
            @endif
        </div>
        <div class="col-start-2 row-start-2 min-w-0">
            @if (! $grouped)
            <div class="flex items-center gap-2 text-sm text-muted-foreground">
                @if ($author !== null)
                <a href="/member/{{ $author['id'] }}" class="truncate font-semibold text-foreground">{{ $author['name'] }}</a>
                @else
                <span class="truncate">{{ $withdrawn }}</span>
                @endif
                @if ($author['isAi'] ?? false)<span class="shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{{ __('AI') }}</span>@endif
                <time datetime="{{ $message['createdAt'] }}" class="shrink-0">{{ $at->format('H:i') }}</time>
            </div>
            @endif
            @if ($message['stickerPicture'] !== null)
            @php($picture = $message['stickerPicture'])
            <div class="{{ $grouped ? '' : 'mt-1' }}"><img alt="{{ $message['body'] }}" sizes="10rem" width="{{ $picture['width'] }}" height="{{ $picture['height'] }}" @foreach (\App\Features\GroupTalk\TalkFirstScreen::fit($picture['fitSources'], $picture['width'], $picture['height']) as $attribute => $value) {{ $attribute }}="{{ $value }}" @endforeach style="width: {{ 10 * $picture['width'] / max($picture['width'], $picture['height']) }}rem" class="block h-auto max-h-40 max-w-40 object-contain"></div>
            @elseif ($hasBody)
            <p class="break-words whitespace-pre-wrap {{ $grouped ? '' : 'mt-1' }}">{{ \App\Features\GroupTalk\TalkFirstScreen::body($message) }}@if ($message['editedAt'] !== null)<span class="ml-1 text-xs text-muted-foreground">({{ __('Edited') }})</span>@endif</p>
            @endif
            @if ($message['editedAt'] !== null && (! $hasBody || $message['stickerPicture'] !== null))
            <p><span class="text-xs text-muted-foreground">({{ __('Edited') }})</span></p>
            @endif
            @if ($message['linkCard'] !== null)
            @include('first-screen.link-card', ['card' => $message['linkCard'], 'beside' => $message['linkCardControl'] === null ? '' : 'pr-11 pointer-coarse:pr-13'])
            @endif
            @if ($message['images'] !== [])
            @include('first-screen.pictures', ['images' => $message['images'], 'class' => $hasBody ? 'mt-2' : ($grouped ? '' : 'mt-1')])
            @endif
            @if ($message['reactions'] !== [])
            <div class="mt-2 flex flex-wrap items-center gap-1">
                @foreach ($message['reactions'] as $chip)
                @php($face = $chip['face'] ?? collect($vocabulary)->firstWhere('emoji', $chip['emoji'])['face'] ?? null)
                <span class="inline-flex min-h-8 items-center gap-1 rounded-full border px-2 text-sm {{ $chip['mine'] ? 'border-selected bg-tint/10 text-foreground' : 'border-input text-muted-foreground' }}">
                    @if ($face === null)
                    <span>{{ $chip['emoji'] }}</span>
                    @elseif ($face['imageUrl'] === null)
                    <span class="rounded-md bg-(--reaction-color) px-1.5 py-0.5 text-xs leading-tight font-bold whitespace-nowrap text-(--reaction-text-color)" style="--reaction-color: {{ $face['color'] }}; --reaction-text-color: {{ $face['textColor'] }}">{{ $face['name'] }}</span>
                    @else
                    <img src="{{ $face['imageUrl'] }}" alt="{{ $face['name'] }}" class="size-5 object-contain">
                    @endif
                    <span class="tabular-nums">{{ $chip['count'] }}</span>
                </span>
                @endforeach
            </div>
            @endif
        </div>
    </div>
</li>
