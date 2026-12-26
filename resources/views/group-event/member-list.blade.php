@extends('layouts.classic')

@section('title', __('Event Members'))

@section('content')
    @if ($participants->isEmpty())
        {{-- OpenPNE 3 memberListError.php swaps the photo table for a plain box once nobody has
             joined. --}}
        <x-classic.parts id="noMembers" name="box" :title="__('Event Members')">
            <div class="body">{{ __('No members to show.') }}</div>
        </x-classic.parts>
    @else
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

    @if ($waitingCount > 0)
        <x-classic.parts id="communityEventWaitingList" name="box" :title="__('Waiting list')">
            <div class="body">
                <ol>
                    @foreach ($waiting as $member)
                        <li><a href="{{ route('member.profile.show', $member) }}">{{ $member->name }}</a><x-classic.ai-mark :is-ai="$member->isAiAccount()" /></li>
                    @endforeach
                </ol>
                @if ($waitingCount > $waiting->count())
                    <p>{{ __('and :count more', ['count' => $waitingCount - $waiting->count()]) }}</p>
                @endif
            </div>
        </x-classic.parts>
    @endif

    <x-classic.parts name="line">
        <a href="{{ route('group.events.show', $event) }}">{{ $event->name }}</a>
    </x-classic.parts>
@endsection
