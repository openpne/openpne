{{-- The reactor list classic-reactions.js puts in its dialog; a fragment, so no script. --}}
@foreach ($groups as $group)
    <div class="reactorsGroup">
        <p class="reactorsHeading"><span class="reactorsEmoji">{{ $group['emoji'] }}</span> {{ $group['count'] }}</p>
        <ul>
            @foreach ($group['members'] as $member)
                <li>
                    <img src="{{ $member['imageUrl'] ?? asset('images/no_image.gif') }}" width="24" height="24" alt="">
                    <a href="{{ route('member.profile.show', $member['id']) }}">{{ $member['name'] }}</a><x-classic.ai-mark :is-ai="$member['isAi']" />
                </li>
            @endforeach
        </ul>
        @if ($group['count'] > count($group['members']))
            <p class="reactorsMore">{{ __('and :count more', ['count' => $group['count'] - count($group['members'])]) }}</p>
        @endif
    </div>
@endforeach
