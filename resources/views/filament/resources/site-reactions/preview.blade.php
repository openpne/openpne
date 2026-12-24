@php($record = $getRecord())
@php($emoji = $record?->kind === \App\Features\Reactions\ReactionKind::Emoji ? $record->name : null)
{{-- wire:ignore: the picture chosen lives only in the browser until it is saved. --}}
<div
    wire:ignore
    x-data="{
        colors: @js($colors),
        kind: @js($record?->kind->value),
        saved: @js($record?->face()['imageUrl'] ?? null),
        chosen: null,
        still: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        get isPicture() { return (this.kind ?? $wire.data.kind) === 'picture' },
        get picture() { return this.chosen ?? this.saved },
        choose(file) {
            if (this.chosen) URL.revokeObjectURL(this.chosen);
            this.chosen = file instanceof Blob && file.type.startsWith('image/') ? URL.createObjectURL(file) : null;
        },
        // FilePond's event names have capitals, which an x-on attribute loses.
        listen: {},
        init() {
            this.listen = { 'FilePond:addfile': (event) => this.choose(event.detail.file?.file), 'FilePond:removefile': () => this.choose(null) };
            for (const name in this.listen) document.addEventListener(name, this.listen[name]);
            this.$watch('$wire.data.effect', () => this.play(this.$refs.first));
        },
        destroy() {
            for (const name in this.listen) document.removeEventListener(name, this.listen[name]);
            this.choose(null);
        },
        play(on, force = false) {
            on.dispatchEvent(new CustomEvent('reaction-effect:play', { bubbles: true, detail: { effect: $wire.data.effect, force } }));
        },
    }"
    data-reaction-preview
>
    @include('filament.resources.site-reactions.face-style')
    <style>
        .reactionPreview { display: grid; grid-template-columns: 1fr 1fr; border: 1px solid rgb(0 0 0 / .15); border-radius: .75rem; overflow: hidden; }
        .reactionPreview > div { display: flex; flex-direction: column; align-items: flex-start; gap: .75rem; min-width: 0; padding: 1rem; font-size: .875rem; }
        .reactionPreviewLight { background: #fff; color: #44403c; color-scheme: light; }
        .reactionPreviewDark { background: #1c1917; color: #d6d3d1; color-scheme: dark; }
        .reactionPreviewChip { display: inline-flex; align-items: center; gap: .25rem; min-height: 2rem; padding: 0 .5rem; border: 1px solid currentColor; border-radius: 999px; cursor: pointer; }
        .reactionPreviewChip .reactionWord { padding: .125rem .375rem; font-size: .75rem; }
        .reactionPreviewChip .reactionPicture { width: 1.25rem; height: 1.25rem; }
    </style>
    <p style="margin-bottom: .5rem; font-size: .875rem; font-weight: 500">{{ __('Preview') }}</p>
    <div class="reactionPreview">
        @foreach (['Light', 'Dark'] as $mode)
            <div class="reactionPreview{{ $mode }}">
                <span>{{ __($mode) }}</span>
                @foreach (['siteReactionFace', 'reactionPreviewChip'] as $size)
                    <button type="button" class="{{ $size }}" @if ($loop->last && $loop->parent->first) x-ref="first" @endif title="{{ __('Try it') }}" x-on:click="play($el)">
                        @if ($emoji !== null)
                            <span data-reaction-face>{{ $emoji }}</span>
                        @else
                            <template x-if="isPicture && picture"><img class="reactionPicture" data-reaction-face alt="" x-bind:src="picture"></template>
                            <template x-if="isPicture && ! picture"><span data-reaction-face style="opacity: .6">{{ __('Image') }}</span></template>
                            <template x-if="! isPicture"><span class="reactionWord" data-reaction-face x-bind:style="{ backgroundColor: colors[$wire.data.color] }" x-text="($wire.data.name ?? '').trim() || @js(__('Word'))"></span></template>
                        @endif
                        @if ($loop->last)
                            <span>3</span>
                        @endif
                    </button>
                @endforeach
            </div>
        @endforeach
    </div>
    <p style="margin-top: .5rem; font-size: .875rem; opacity: .75">{{ __('Press one to see the effect.') }}</p>
    <div x-show="still" x-cloak style="margin-top: .5rem; font-size: .875rem">
        <p>{{ __('This device is set to show less motion, so effects do not play on it.') }}</p>
        <button type="button" style="text-decoration: underline; cursor: pointer" x-on:click="play($refs.first, true)">{{ __('Play it here anyway') }}</button>
    </div>
</div>
