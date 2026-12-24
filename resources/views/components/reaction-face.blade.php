{{-- What stands for a reaction: the emoji, a word on its color, or a picture. classic-reactions.js draws the same. --}}
@props(['emoji', 'face' => null])
@if ($face === null)<span data-reaction-face>{{ $emoji }}</span>@elseif ($face['imageUrl'] !== null)<img class="reactionPicture" data-reaction-face src="{{ $face['imageUrl'] }}" alt="{{ $face['name'] }}" title="{{ $face['name'] }}">@else<span class="reactionWord" data-reaction-face style="background-color: {{ $face['color'] }}; color: {{ $face['textColor'] }}">{{ $face['name'] }}</span>@endif
