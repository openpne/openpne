{{-- A poll under a body, as PollSerializer::poll() shapes it (docs/internals/polls.md, "Classic"). A choice
     is a form of its own, so it can be pressed without a script. Making one and ending one are Modern's. --}}
@props(['poll'])
@once
    <style>
        /* A detail box rules off every div inside its dd, over this one's own frame. */
        .diaryDetailBox dd div.poll,
        .topicDetailBox dd div.poll { border-top: 1px solid #DDDDDD; }
        .poll { margin: 0.8em 0; padding: 0.6em 0.8em; max-width: 32em; border: 1px solid #DDDDDD; border-radius: 4px; background: #FFFFFF; }
        .poll p { margin: 0 0 0.3em; overflow-wrap: anywhere; }
        .poll .pollQuestion { font-weight: bold; }
        .poll .pollNote { font-size: 0.9em; color: #666666; }
        .poll ul, .poll li { list-style: none; margin: 0; padding: 0; }
        .poll form { margin: 0; }
        .pollChoice { box-sizing: border-box; display: block; width: 100%; margin: 0 0 0.3em; padding: 0.5em 0.6em; border: 1px solid #BBBBBB; border-radius: 4px; background: linear-gradient(#EEEEEE, #EEEEEE) no-repeat 0 0 / var(--share) 100% #FFFFFF; color: #000000; font: inherit; text-align: left; overflow-wrap: anywhere; }
        button.pollChoice { cursor: pointer; }
        button.pollChoice:hover { border-color: #333333; }
        div.pollChoice { border-color: #DDDDDD; }
        .pollChoiceMine { background-image: linear-gradient(#CFE0F5, #CFE0F5); }
        .pollCount { float: right; margin-left: 0.8em; }
    </style>
@endonce
<div class="poll"@if ($poll['source'] === null) id="poll-{{ $poll['id'] }}"@endif>
    @if ($poll['source'] !== null)
        <p class="pollNote">@if ($poll['source']['author'] !== null){{ __("From :name's poll", ['name' => $poll['source']['author']]) }} · @endif<a href="{{ $poll['source']['url'] }}">{{ $poll['source']['place'] }}</a></p>
    @endif
    @unless ($poll['isAsked'])
        <p class="pollQuestion">{{ $poll['question'] }}</p>
    @endunless
    <p class="pollNote">{{ $poll['multiple'] ? __('Choose as many as you like') : __('Choose one') }} · {{ $poll['showsNames'] ? __('Names are shown') : __('Only the numbers are shown') }}</p>
    <ul>
        @foreach ($poll['options'] as $option)
            @php($share = $poll['voters'] === 0 ? 0 : round($option['count'] / $poll['voters'] * 100, 1))
            @php($count = $option['count'] === 1 ? __('1 person') : __(':count people', ['count' => $option['count']]))
            <li>
                @if ($poll['canVote'] && ! $poll['ended'])
                    <form method="POST" action="{{ route('polls.vote', $poll['id']) }}">
                        @csrf
                        <input type="hidden" name="option" value="{{ $option['id'] }}">
                        <button type="submit" name="chosen" value="{{ $option['mine'] ? 0 : 1 }}" class="pollChoice{{ $option['mine'] ? ' pollChoiceMine' : '' }}" style="--share: {{ $share }}%" aria-pressed="{{ $option['mine'] ? 'true' : 'false' }}"><span class="pollCount">{{ $count }}</span>{{ $option['mine'] ? '✓ ' : '' }}{{ $option['label'] }}</button>
                    </form>
                @else
                    <div class="pollChoice{{ $option['mine'] ? ' pollChoiceMine' : '' }}" style="--share: {{ $share }}%"><span class="pollCount">{{ $count }}</span>{{ $option['mine'] ? '✓ ' : '' }}{{ $option['label'] }}</div>
                @endif
            </li>
        @endforeach
    </ul>
    <p class="pollNote">
        {{ match ($poll['voters']) { 0 => __('No votes yet'), 1 => __('1 person voted'), default => __(':count people voted', ['count' => $poll['voters']]) } }}
        @if ($poll['ended'])
            · {{ __('Ended') }}
        @elseif ($poll['closesAt'] !== null)
            · {{ __('Until :time', ['time' => \App\Support\LocalizedDate::dateTime(\Carbon\CarbonImmutable::parse($poll['closesAt'])->setTimezone(config('app.timezone')))]) }}
        @endif
        @if ($poll['showsNames'] && $poll['needs'] !== 'signIn' && $poll['voters'] > 0)
            · <a href="{{ route('polls.voters', $poll['id']) }}">{{ __('See who chose') }}</a>
        @endif
    </p>
    @if (! $poll['ended'] && $poll['needs'] !== null)
        <p class="pollNote">
            @if ($poll['needs'] === 'signIn')
                <a href="{{ route('login') }}">{{ __('Log in to vote') }}</a>
            @else
                {{ __('Join this %community% to vote.') }}
            @endif
        </p>
    @endif
</div>
