@extends('layouts.classic')

@section('title', $event->name)

@section('content')
    {{-- OpenPNE 3 showSuccess.php renders the event as a listBox whose id is the bare
         "communityEvent" (skins target it), headed "[community] Event", one th/td row per field
         with the body — images and text — as a row of its own; deletion is reached from the edit
         screen, and a viewer who may delete but not edit (a sub-admin) gets a Delete button in the
         Edit button's place. --}}
    <x-classic.parts id="communityEvent" name="listBox" :title="'['.$event->group->name.'] '.__('Event')">
        <table>
            <tr>
                <th>{{ __('Writer') }}</th>
                <td>
                    @if ($event->member)
                        <a href="{{ route('member.profile.show', $event->member) }}">{{ $event->member->name }}</a><x-classic.ai-mark :is-ai="$event->member->isAiAccount()" />
                    @else
                        {{ __('%Withdrawn_member%') }}
                    @endif
                </td>
            </tr>
            <tr>
                <th>{{ __('Name') }}</th>
                <td>{{ $event->name }}</td>
            </tr>
            <tr>
                <th>{{ __('Open date') }}</th>
                <td>
                    {{ \App\Support\LocalizedDate::date($event->open_date) }}
                    @if ($event->open_time !== null)
                        {{ $event->open_time }}
                    @endif
                    @if ($event->open_date_comment !== '')
                        {{ $event->open_date_comment }}
                    @endif
                </td>
            </tr>
            <tr>
                <th>{{ __('Area') }}</th>
                {{-- Rendered as user text so a bare venue/online-meeting URL autolinks. --}}
                <td><x-user-text :value="$event->area" /><x-youtube-players :videos="\App\LinkCard\BodyAttachments::videos($event->area)" /></td>
            </tr>
            <tr>
                <th>{{ __('Body') }}</th>
                <td>
                    @include('group-event._images', ['images' => $event->images])
                    @include('group-topic._files', ['images' => $event->images])
                    <x-classic.body-with-cards :record="$event" />
                    <x-classic.reactions :item="$event" :chips="$eventReactions" :friends="$eventFriendReactors" :vocabulary="$reactionVocabulary" route="group.events.reactions" :params="$event" :can-react="$canComment" :can-list="$canComment" />
                </td>
            </tr>
            <tr>
                <th>{{ __('Application deadline') }}</th>
                <td>{{ $event->application_deadline ? \App\Support\LocalizedDate::date($event->application_deadline) : '' }}</td>
            </tr>
            <tr>
                <th>{{ __('Capacity') }}</th>
                <td>{{ $event->capacity ?? '' }}</td>
            </tr>
            <tr>
                <th>{{ __('Number of participants') }}</th>
                <td>
                    {{ $event->participantCount() }}
                    @if ($event->participantCount() > 0)
                        (<a href="{{ route('group.events.member_list', $event) }}">{{ __('See Member List') }}</a>)
                    @endif
                </td>
            </tr>
            @if ($waitingCount > 0)
                <tr>
                    <th>{{ __('Waiting list') }}</th>
                    <td>
                        {{ $waitingCount }}
                        @if ($waitingPosition !== null && $isFull && ! $isClosed && ! $isExpired)
                            <br>{{ __('You are number :position on the waiting list. When a place opens on your turn, you take part at once and are told so.', ['position' => $waitingPosition]) }}
                        @elseif ($waitingPosition !== null && ($isClosed || $isExpired))
                            <br>{{ __('No place opened for you on the waiting list.') }}
                        @endif
                    </td>
                </tr>
            @endif
        </table>
    </x-classic.parts>
    @if ($slots !== [])
        @include('group-event._slots')
    @endif
    {{-- showSuccess.php puts the Edit button after the box, not inside it. --}}
    @if ($canEdit)
        <div class="operation">
            <form action="{{ route('group.events.edit', $event) }}" method="get">
                <ul class="moreInfo button">
                    <li><input class="input_submit" type="submit" value="{{ __('Edit') }}"></li>
                </ul>
            </form>
        </div>
    @elseif ($canDelete)
        <div class="operation">
            <form action="{{ route('group.events.delete.show', $event) }}" method="get">
                <ul class="moreInfo button">
                    <li><input class="input_submit" type="submit" value="{{ __('Delete') }}"></li>
                </ul>
            </form>
        </div>
    @endif

    {{-- OpenPNE 3 had no waiting list. A form of its own, as the comment form requires a comment. --}}
    @if ($canComment && ! $isParticipant && ! $isClosed && ! $isExpired && $isFull && ($acceptsWaiting || $waitingPosition !== null))
        <div class="operation">
            <form action="{{ route($waitingPosition === null ? 'group.events.waiting.store' : 'group.events.waiting.delete', $event) }}" method="post">
                @csrf
                <ul class="moreInfo button">
                    <li><input class="input_submit" type="submit" value="{{ $waitingPosition === null ? __('Join the waiting list') : __('Leave the waiting list') }}"></li>
                </ul>
            </form>
        </div>
    @endif

    @if ($thread->total > 0)
        <x-classic.parts id="communityEvent_comment_list" name="commentList" :hand-written="true" :title="__('Comments')">
            {{-- Reversible pager (fixed size 20), order toggle. --}}
            @if ($thread->hasPages())
                <div class="pagerRelative">
                    @if ($thread->ascending)
                        <a href="{{ $thread->link(1, false) }}">{{ __('View Latest') }}</a>
                    @else
                        <a href="{{ $thread->link(1, true) }}">{{ __('View Oldest First') }}</a>
                    @endif
                </div>
                <x-classic.comment-pager :thread="$thread" />
            @endif

            @foreach ($thread->comments as $comment)
                <dl id="comment-{{ $comment->getKey() }}">
                    <dt>@foreach (\App\Support\LocalizedDate::dateTimeLines($comment->created_at) as $line)@if (! $loop->first)<br />@endif{{ $line }}@endforeach</dt>
                    <dd>
                        <div class="title">
                            <p class="heading">
                                <strong>{{ $comment->number }}</strong>:
                                @if ($comment->member)
                                    <a href="{{ route('member.profile.show', $comment->member) }}">{{ $comment->member->name }}</a><x-classic.ai-mark :is-ai="$comment->member->isAiAccount()" />
                                @else
                                    {{ __('%Withdrawn_member%') }}
                                @endif
                                @if (\App\Features\GroupEvent\GroupEventAccess::canDeleteComment($comment, auth()->user()))
                                    <a href="{{ route('group.events.comment.delete.show', $comment) }}">{{ __('Delete') }}</a>
                                @endif
                                @if ($commentReplyLink && $canComment)
                                    <a class="reply" href="#communityEvent_comment_form" data-comment-reply="#community_event_comment_body" data-number="{{ $comment->number }}" data-name="{{ $comment->member?->name ?? __('%Withdrawn_member%') }}">{{ __('Reply') }}</a>
                                @endif
                            </p>
                        </div>
                        <div class="body">
                            @include('group-event._images', ['images' => $comment->images])
                            @include('group-topic._files', ['images' => $comment->images])
                            <p class="text">@if ($comment->pictureSticker?->file)<x-classic.picture-sticker :message="$comment" />@else<x-user-text :value="$comment->body" />@endif</p>
                            <x-link-card :record="$comment" />
                        </div>
                        <x-classic.reactions :item="$comment" :chips="$commentReactions[$comment->getKey()] ?? []" :friends="$commentFriendReactors[$comment->getKey()] ?? []" :vocabulary="$reactionVocabulary" route="group.events.comment.reactions" :params="$comment" :can-react="$canComment" :can-list="$canComment" />
                    </dd>
                </dl>
            @endforeach
            @if ($thread->hasPages())
                <x-classic.comment-pager :thread="$thread" />
            @endif
        </x-classic.parts>
    @endif
    @if ($commentReplyLink && $canComment)
        @once
            <script src="{{ versioned_asset('js/classic-comment-reply.js') }}" defer></script>
        @endonce
    @endif

    @if ($canComment)
        {{-- OpenPNE 3 hand-writes this one instead of calling its form helper: the <form> wraps a
             lone .parts.form, not the other way round, and the box carries no id. --}}
        <form method="POST" action="{{ route('group.events.comment.store', $event) }}" enctype="multipart/form-data">
            @csrf
            <x-classic.parts id="communityEvent_comment_form" name="form" :hand-written="true" :single="true" :title="__('Post a new event comment')">
                <x-classic.required-notice />
                <table>
                    <tr>
                        <th><label for="community_event_comment_body">{{ __('Comment') }} <x-classic.required-mark /></label></th>
                        <td>
                            <textarea id="community_event_comment_body" name="body" rows="8" required>{{ old('body') }}</textarea>
                            @error('body')<p class="error">{{ $message }}</p>@enderror
                        </td>
                    </tr>
                    <x-classic.photo-rows name="community_event_comment" />
                </table>
                <div class="operation">
                    <ul class="moreInfo button">
                        {{-- The participate/cancel button only shows while the roster is open:
                             hidden once closed/expired, and "Participate" is hidden when the
                             viewer is already in or the event is full. --}}
                        @if (! $isClosed && ! $isExpired)
                            @if ($isParticipant)
                                <li><input type="submit" name="cancel" class="input_submit" value="{{ __('Cancel participation') }}"></li>
                            @elseif (! $isFull && $slots === [])
                                <li><input type="submit" name="participate" class="input_submit" value="{{ __('Participate in this event') }}"></li>
                            @endif
                        @endif
                        <li><input type="submit" name="comment" class="input_submit" value="{{ __('Add a comment only') }}"></li>
                    </ul>
                </div>
            </x-classic.parts>
        </form>
    @endif

    @if (isset($reactionVocabulary) && auth()->check() && \App\Support\Feature::Reactions->enabled())
        @include('reactions._classic-scripts')
    @endif

    {{-- OpenPNE 3 closes the page with this line box, linking to the community top page. --}}
    <x-classic.parts id="linkLine" name="line">
        <a href="{{ route('group.show', $event->group) }}">[{{ $event->group->name }}] {{ __('%Community% Top Page') }}</a>
    </x-classic.parts>
@endsection
