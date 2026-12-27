{{-- The head and the text of pages/diary/show.tsx. The class names are its own: change both together. --}}
@php($author = $diary['author'])
@component('first-screen.frame', ['opensAt' => 'top', 'props' => $props, 'path' => $path, 'name' => $author['name']])
<div class="flex min-h-full flex-1 flex-col space-y-4 px-3 pt-4 text-foreground sm:px-4">
    @if ($diary['title'] === '')
    <h1 class="sr-only">{{ $diary['label'] }}</h1>
    @else
    <h1 class="text-xl font-semibold break-words text-foreground">{{ $diary['title'] }}</h1>
    @endif
    {{-- Open at its foot, as what goes on under the text is React's to draw. --}}
    <div class="flex-1 overflow-hidden rounded-t-card border border-b-0 border-border bg-card text-card-foreground shadow-card">
        <div class="space-y-4 px-4 py-4 sm:px-5">
            <div class="flex items-center gap-2 text-sm text-muted-foreground">
                <a href="/member/{{ $author['id'] }}" tabindex="-1" aria-hidden="true" class="flex shrink-0">@include('first-screen.avatar')</a>
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                        <a href="/member/{{ $author['id'] }}" class="min-w-0 truncate font-semibold text-foreground">{{ $author['name'] }}</a>
                        @if ($author['isAi'])<span class="shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{{ __('AI') }}</span>@endif
                    </div>
                    <div class="text-xs"><time datetime="{{ $diary['createdAt'] }}">{{ $at }}</time></div>
                </div>
                <span aria-hidden="true" class="inline-flex size-8 shrink-0 items-center justify-center rounded-full opacity-50 pointer-coarse:size-11">@include('first-screen.icon', ['name' => 'ellipsis', 'class' => 'size-4'])</span>
            </div>
            @if ($runs !== [])
            <div class="space-y-3">
                @foreach ($runs as $run)
                @if ($run['bodyHtml'] === null)
                <div class="break-words whitespace-pre-wrap">{{ \App\Support\FirstScreenText::of($run['body']) }}</div>
                @else
                {{-- The sanitizer's own output, which React puts in as it is too (components/rich-body.tsx). --}}
                <div class="rich-body break-words">{!! $run['bodyHtml'] !!}</div>
                @endif
                @endforeach
            </div>
            @endif
        </div>
    </div>
</div>
@endcomponent
