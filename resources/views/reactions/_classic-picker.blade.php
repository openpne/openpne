{{-- Drawn once a page and filled in for each box by ClassicPicker. In the site's order, with a new block wherever it turns from emoji to the site's own or back. --}}
@foreach (collect($vocabulary)->chunkWhile(fn (array $option, int $key, $chunk): bool => isset($option['face']) === isset($chunk->last()['face'])) as $run)
<span class="{{ isset($run->first()['face']) ? 'reactionPickerOwn' : 'reactionPickerEmoji' }}">
@foreach ($run as $i => $option)
<button type="submit" name="emoji" value="{{ $option['emoji'] }}" formaction="{!! \App\Features\Reactions\ClassicPicker::action($i) !!}" aria-pressed="{!! \App\Features\Reactions\ClassicPicker::pressed($i) !!}" data-reaction-effect="{{ $option['effect'] }}"><x-reaction-face :emoji="$option['emoji']" :face="$option['face'] ?? null" /></button>
@endforeach
</span>
@endforeach
