{{-- The foot of pages/group/talk/index.tsx and its composer. The class names are theirs: change both together. --}}
@php($bell = match (true) {
    ! $props['isMember'] => null,
    in_array($props['notifyLevel'], ['mentions', 'none'], true) => 'bell-off',
    default => 'bell',
})
@component('first-screen.frame', [
    'opensAt' => $cut ? 'cut' : 'foot',
    'props' => $props,
    'path' => $path,
    'name' => $props['group']['name'],
    'bell' => $bell,
    'find' => ['href' => '/groups/'.$props['group']['id'].'/talk/search', 'label' => __('Search the talk')],
])
<div class="px-3 sm:px-4 {{ $cut ? 'flex flex-1 flex-col' : 'space-y-4 pt-4' }}">
    @if (! $cut)
    <h1 class="min-w-0 text-xl font-semibold break-words text-foreground">{{ __('Talk') }}</h1>
    @endif
    @if ($hint)
    <p class="flex items-center gap-2 rounded-xl border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground"><span class="min-w-0 flex-1 not-pointer-coarse:hidden">{{ __('Press and hold to react and more.') }}</span><span class="min-w-0 flex-1 pointer-coarse:hidden">{{ __('Hover to react and more.') }}</span><span aria-hidden="true" class="inline-flex size-8 shrink-0 items-center justify-center">@include('first-screen.icon', ['name' => 'x', 'class' => 'size-4'])</span></p>
    @endif
    <ul class="-mx-3 bg-card pb-3 text-card-foreground sm:-mx-4 {{ $cut ? 'flex flex-1 flex-col justify-end' : 'border-t border-border' }}">
        @foreach ($rows as $row)
        @include('first-screen.talk-row', [...$row, 'author' => $row['message']['author'], 'reference' => $row['message']['inReplyTo'], 'vocabulary' => $props['reactionVocabulary']])
        @endforeach
    </ul>
</div>
@slot('foot')
{{-- No field: what is typed into one would be gone when React draws its own. --}}
<div aria-hidden="true" data-first-composer class="mx-auto w-full max-w-[45rem] shrink-0 border-t border-border bg-background px-3 py-2 sm:px-4">
    <div class="flex items-end gap-2 text-muted-foreground opacity-50">
        <span class="flex shrink-0">
            @foreach (['paperclip' => true, 'sticker' => $props['stickers'] !== null, 'chart-column' => \App\Features\GroupTalk\TalkFirstScreen::takesPoll($props)] as $icon => $offered)
            @if ($offered)<span class="inline-flex size-11 items-center justify-center">@include('first-screen.icon', ['name' => $icon, 'class' => 'size-5'])</span>@endif
            @endforeach
        </span>
        <span data-first-field class="min-h-11 min-w-0 flex-1 truncate rounded-2xl border border-field-border bg-field px-3 py-2.25 text-base leading-6 shadow-sm">{{ __('Message') }}</span>
        <span class="inline-flex size-11 shrink-0 items-center justify-center rounded-field bg-primary text-primary-foreground">@include('first-screen.icon', ['name' => 'send-horizontal', 'class' => 'size-5'])</span>
    </div>
</div>
@endslot
@endcomponent
