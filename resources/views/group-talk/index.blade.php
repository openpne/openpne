@extends('layouts.classic')

@use('App\Features\GroupTalk\TalkNotifyLevel')

@php($title = __(':name talk', ['name' => $group->name]))

@section('title', $title)

@section('content')
    @include('timeline._stylesheets')
    @include('timeline._scripts')
    {{-- OpenPNE 3's _timelineCommunity.php: the box it wrote by hand around div.timeline, filled
         client-side from the API; here the rows are rendered server-side, newest first, with the
         pager beside the list as the way on without the script. --}}
    <x-classic.parts id="communityTimeline" name="communityTimeline" :hand-written="true" :title="$title">
        <div class="timeline" data-timeline-container @if ($pollUrl !== null) data-timeline-poll="{{ $pollUrl }}" data-timeline-poll-arrived="{{ __('New messages arrived.') }}" @if ($canPost) data-timeline-poll-read="{{ route('group.talk.read', $group) }}" @endif @endif>
            @if ($canPost)
                @include('group-talk._compose')
            @endif
            <div id="timeline-list">
                @foreach ($messages as $message)
                    @include('group-talk._message', ['message' => $message])
                @endforeach
            </div>
            @if ($loadMoreUrl !== null)
                @include('timeline._loadmore', ['nextUrl' => $loadMoreUrl])
            @endif
        </div>
        @if ($messages->isEmpty())
            <p data-timeline-empty>{{ $newerUrl !== null ? __('No older posts.') : __('No messages yet.') }}</p>
        @endif
        <div data-timeline-pager><x-classic.stream-pager :older-url="$olderUrl" :newer-url="$newerUrl" /></div>
        @if ($canPost)
            <div class="operation">
                <form method="POST" action="{{ route('group.talk.notify', $group) }}">
                    @csrf
                    <p>
                        <label>{{ __('Notifications of this %community%') }}
                            <select name="level">
                                <option value="">{{ __('As in your notification settings') }}</option>
                                @foreach (TalkNotifyLevel::cases() as $level)
                                    <option value="{{ $level->value }}" @selected($notifyLevel === $level)>{{ __($level->label()) }}</option>
                                @endforeach
                            </select>
                        </label>
                    </p>
                    <p>{{ __($notifyLevel?->description() ?? TalkNotifyLevel::defaultDescription($newMessagesNotified)) }}</p>
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                    </ul>
                </form>
            </div>
        @endif
    </x-classic.parts>
@endsection
