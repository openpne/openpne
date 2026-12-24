@php($record = $getRecord())
<div class="fi-ta-text" style="padding: .5rem .75rem">
    @include('filament.resources.site-reactions.face-style')
    <button type="button" class="siteReactionFace" title="{{ __('Try it') }}" x-on:click.stop.prevent="$dispatch('reaction-effect:play', @js(['effect' => $record->effect->value]))">
        <x-reaction-face :emoji="$record->token()" :face="$record->face()" />
    </button>
</div>
