{{-- Every button names its own formaction, so the form works without classic-reactions.js (docs/internals/reactions.md, "Classic"). --}}
@props(['item', 'chips' => [], 'friends' => [], 'vocabulary' => [], 'route', 'params', 'canReact', 'canList'])
@auth
@if ($chips !== [] || ($canReact && $vocabulary !== []))
    @php($store = route($route.'.store', $params))
    @php($delete = route($route.'.delete', $params))
    @php($offered = array_column($vocabulary, null, 'emoji'))
    <div class="like" id="{{ \App\Features\Reactions\ReactionResponse::anchor($item) }}" data-reactions="{{ $item->getMorphClass() }}-{{ $item->getKey() }}"@if ($canList) data-reactions-list="{{ route($route.'.index', $params) }}"@endif>
        @if ($canReact)
            <form method="POST" action="{{ $store }}" data-reactions-store="{{ $store }}" data-reactions-delete="{{ $delete }}">
                @csrf
                <input type="hidden" name="respond" value="page">
                <span class="reactionChips">
                    @foreach ($chips as $chip)
                        @if (! $chip['mine'] && ! isset($offered[$chip['emoji']]))
                            <span class="reactionChip" data-emoji="{{ $chip['emoji'] }}"@if ($canList) tabindex="0"@endif><x-reaction-face :emoji="$chip['emoji']" :face="$chip['face'] ?? null" /> <span class="reactionCount">{{ $chip['count'] }}</span></span>
                            @continue
                        @endif
                        <button type="submit" class="reactionChip" name="emoji" value="{{ $chip['emoji'] }}" formaction="{{ $chip['mine'] ? $delete : $store }}" aria-pressed="{{ $chip['mine'] ? 'true' : 'false' }}"><x-reaction-face :emoji="$chip['emoji']" :face="$chip['face'] ?? null" /> <span class="reactionCount">{{ $chip['count'] }}</span></button>
                    @endforeach
                </span>
                @if ($vocabulary !== [])
                <details class="reactionAdd">
                    <summary title="{{ __('Add a reaction') }}"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M13.267 2.08a10 10 0 1 0 8.653 8.653"/><path d="M15 10V9"/><path d="M16 5h6"/><path d="M16.472 15a6 6 0 0 1-8.943 0"/><path d="M19 2v6"/><path d="M9 10V9"/></svg><span class="reactionLabel">{{ __('Add a reaction') }}</span></summary>
                    <span class="reactionPicker" role="group" aria-label="{{ __('Reactions') }}">
                        {{-- In the site's order, with a new block wherever it turns from emoji to the site's own or back. --}}
                        @foreach (collect($vocabulary)->chunkWhile(fn (array $option, int $key, $chunk): bool => isset($option['face']) === isset($chunk->last()['face'])) as $run)
                            <span class="{{ isset($run->first()['face']) ? 'reactionPickerOwn' : 'reactionPickerEmoji' }}">
                                @foreach ($run as $option)
                                    @php($mine = collect($chips)->contains(fn (array $chip): bool => $chip['emoji'] === $option['emoji'] && $chip['mine']))
                                    <button type="submit" name="emoji" value="{{ $option['emoji'] }}" formaction="{{ $mine ? $delete : $store }}" aria-pressed="{{ $mine ? 'true' : 'false' }}" data-reaction-effect="{{ $option['effect'] }}"><x-reaction-face :emoji="$option['emoji']" :face="$option['face'] ?? null" /></button>
                                @endforeach
                            </span>
                        @endforeach
                    </span>
                </details>
                @endif
            </form>
        @else
            <span class="reactionChips">
                @foreach ($chips as $chip)
                    <span class="reactionChip{{ $chip['mine'] ? ' reactionChipMine' : '' }}" data-emoji="{{ $chip['emoji'] }}"@if ($canList) tabindex="0"@endif><x-reaction-face :emoji="$chip['emoji']" :face="$chip['face'] ?? null" /> <span class="reactionCount">{{ $chip['count'] }}</span></span>
                @endforeach
            </span>
        @endif
        {{-- Only to a reader the reactor route admits, as the names in the list are. --}}
        @if ($canList && $friends !== [])
            @php([$before, $after] = array_pad(explode(':names', __(':names reacted'), 2), 2, ''))
            <p class="reactionFriends">{{ $before }}@foreach ($friends as $friend)@if (! $loop->first), @endif<a href="{{ route('member.profile.show', ['member' => $friend['id']]) }}">{{ $friend['name'] }}</a>@endforeach{{ $after }}</p>
        @endif
    </div>
@endif
@endauth
