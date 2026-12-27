@extends('layouts.classic')

@section('title', __('Event Members'))

@section('content')
    @if ($participants->isEmpty() && $nonMembers['count'] === 0)
        {{-- OpenPNE 3 memberListError.php swaps the photo table for a plain box once nobody has
             joined. --}}
        <x-classic.parts id="noMembers" name="box" :title="__('Event Members')">
            <div class="body">{{ __('No members to show.') }}</div>
        </x-classic.parts>
    @elseif ($participants->isNotEmpty())
        @php
            $items = $participants->map(fn ($member) => [
                'url' => route('member.profile.show', $member),
                'file' => $member->avatarFile(),
                'name' => $member->name,
                'isAi' => $member->isAiAccount(),
                'count' => \App\Support\Feature::Friend->enabled() ? $member->friendships_count : null,
            ])->all();
        @endphp

        <x-classic.parts id="communityEventMembersList" name="photoTable" :title="__('Event Members')">
            <x-classic.photo-table :items="$items" :paginator="$participants->withQueryString()" />
        </x-classic.parts>
    @endif

    @foreach ($slots as $slot)
        @php($inSlot = $participants->filter(fn ($member) => $member->pivot->group_event_slot_id === $slot['id']))
        {{-- Whoever is on another page is listed there. --}}
        @continue($inSlot->isEmpty())
        <x-classic.parts :id="'communityEventSlot_'.$slot['id']" name="box" :title="$slot['name']">
            <div class="body">
                @foreach ($inSlot as $member)
                    <a href="{{ route('member.profile.show', $member) }}">{{ $member->name }}</a><x-classic.ai-mark :is-ai="$member->isAiAccount()" />@if (! $loop->last), @endif
                @endforeach
            </div>
        </x-classic.parts>
    @endforeach

    {{-- OpenPNE 3 had members alone. Adding somebody is Modern's. --}}
    @if ($nonMembers['count'] > 0)
        <x-classic.parts id="communityEventNonMembers" name="box" :title="__('People without an account (:count)', ['count' => $nonMembers['count']])">
            <div class="body">
                @if ($nonMembers['people'] === null)
                    {{ __('Signed up by the organizer.') }}
                @else
                    <ul>
                        @foreach ($nonMembers['people'] as $person)
                            <li>{{ $person['name'] }}@if ($person['slotId'] !== null) ({{ collect($slots)->firstWhere('id', $person['slotId'])['name'] ?? '' }})@endif</li>
                        @endforeach
                    </ul>
                    <p>{{ __('Only those who can edit this event see the names. Others see how many there are.') }}</p>
                @endif
            </div>
        </x-classic.parts>
    @endif

    @foreach ($slots === [] ? [['id' => null, 'name' => null, 'waitingCount' => $waitingCount]] : $slots as $slot)
        @continue($slot['waitingCount'] === 0)
        @php($inTurn = $waiting->where('group_event_slot_id', $slot['id']))
        <x-classic.parts :id="$slot['id'] === null ? 'communityEventWaitingList' : 'communityEventWaitingList_'.$slot['id']" name="box" :title="__('Waiting list').($slot['name'] === null ? '' : ': '.$slot['name'])">
            <div class="body">
                <ol>
                    @foreach ($inTurn as $wait)
                        <li><a href="{{ route('member.profile.show', $wait->member) }}">{{ $wait->member->name }}</a><x-classic.ai-mark :is-ai="$wait->member->isAiAccount()" /></li>
                    @endforeach
                </ol>
                @if ($slot['waitingCount'] > $inTurn->count())
                    <p>{{ __('and :count more', ['count' => $slot['waitingCount'] - $inTurn->count()]) }}</p>
                @endif
            </div>
        </x-classic.parts>
    @endforeach

    <x-classic.parts name="line">
        <a href="{{ route('group.events.show', $event) }}">{{ $event->name }}</a>
    </x-classic.parts>
@endsection
