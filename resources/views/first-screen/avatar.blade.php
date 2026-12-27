{{-- components/avatar.tsx at its `md`, beside the name; $author null for one who has withdrawn. --}}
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
