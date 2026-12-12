{{-- One item's reactions on a Classic screen (docs/internals/reactions.md, "Classic"). Every button
     names its own formaction, so the form works without classic-reactions.js and the script never
     falls back to the form's action. An empty vocabulary draws nothing. `canList` decides only
     whether the script offers the reactor list; the list's route keeps its own gate. --}}
@props(['item', 'chips' => [], 'vocabulary' => [], 'route', 'params', 'canReact' => true, 'canList' => true])
@auth
@if ($vocabulary !== [] && ($canReact || $chips !== []))
    @php($store = route($route.'.store', $params))
    @php($delete = route($route.'.delete', $params))
    <div class="like" id="{{ \App\Features\Reactions\ReactionResponse::anchor($item) }}" data-reactions="{{ $item->getMorphClass() }}-{{ $item->getKey() }}"@if ($canList) data-reactions-list="{{ route($route.'.index', $params) }}"@endif>
        @if ($canReact)
            <form method="POST" action="{{ $store }}" data-reactions-store="{{ $store }}" data-reactions-delete="{{ $delete }}">
                @csrf
                <input type="hidden" name="respond" value="page">
                <span class="reactionChips">
                    @foreach ($chips as $chip)
                        <button type="submit" class="reactionChip" name="emoji" value="{{ $chip['emoji'] }}" formaction="{{ $chip['mine'] ? $delete : $store }}" aria-pressed="{{ $chip['mine'] ? 'true' : 'false' }}">{{ $chip['emoji'] }} <span class="reactionCount">{{ $chip['count'] }}</span></button>
                    @endforeach
                </span>
                <details class="reactionAdd">
                    <summary>{{ __('Add a reaction') }}</summary>
                    <span class="reactionPicker" role="group" aria-label="{{ __('Reactions') }}">
                        @foreach ($vocabulary as $emoji)
                            @php($mine = collect($chips)->contains(fn (array $chip): bool => $chip['emoji'] === $emoji && $chip['mine']))
                            <button type="submit" name="emoji" value="{{ $emoji }}" formaction="{{ $mine ? $delete : $store }}" aria-pressed="{{ $mine ? 'true' : 'false' }}">{{ $emoji }}</button>
                        @endforeach
                    </span>
                </details>
            </form>
        @else
            <span class="reactionChips">
                @foreach ($chips as $chip)
                    <span class="reactionChip">{{ $chip['emoji'] }} <span class="reactionCount">{{ $chip['count'] }}</span></span>
                @endforeach
            </span>
        @endif
    </div>
@endif
@endauth
