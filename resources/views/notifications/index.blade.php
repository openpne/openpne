@extends('layouts.classic')

@use('App\Features\Member\MemberConfigCategory')

@section('title', __('Notifications'))

@section('content')
    {{-- No OpenPNE 3 screen to port: the feed borrows the recentList skin the diary and board
         lists use (one dl per row, datetime in the dt), with the row's sentence as the submit that
         opens it. Where a row leads is decided by that POST, so listing costs no per-row lookup. --}}
    {{-- Opening a row marks it read, so it submits rather than links. The chrome comes off so a
         row still reads as a row: `input_submit` is OpenPNE 3's styling for a form's confirm
         button, and color is inherited so a theme's own palette carries. --}}
    @once
        {{-- Class selectors, not ids: this block sits after the site's own CSS, so a site beats it
             with an ordinary more-specific selector. Ids here would leave nothing to outrank. --}}
        <style>
            .notificationFeedRow { display: inline; }
            .notificationFeedLink { padding: 0; border: 0; background: none; font: inherit; color: inherit; text-align: left; text-decoration: underline; cursor: pointer; }
            .notificationFeedExcerpt { white-space: pre-line; overflow-wrap: anywhere; }
        </style>
        {{-- Opening a row marks it read and leaves, so the copy the browser keeps for back is already
             wrong by the time the member presses it. See public/js/classic-refresh-on-restore.js. --}}
        <script src="{{ versioned_asset('js/classic-refresh-on-restore.js') }}" defer></script>
    @endonce
    <x-classic.parts id="notification_feed" name="recentList" :title="__('Notifications')">
        <x-classic.stream-pager :older-url="$olderUrl" :newer-url="$newerUrl" />
        @if ($feed->isEmpty())
            <div class="body">{{ $newerUrl !== null ? __('No older notifications.') : __('No notifications yet.') }}</div>
        @else
            @foreach ($feed as $item)
                <dl>
                    <dt>@if ($item->createdAt){{ \App\Support\LocalizedDate::dateTime($item->createdAt) }}@endif</dt>
                    <dd>
                        <form method="POST" action="{{ route('notifications.open', $item->id) }}" class="notificationFeedRow">
                            @csrf
                            {{-- Unread is the row's emphasis, not a color: strong carries it to a
                                 screen reader too, and the skins already style it. --}}
                            <button type="submit" class="notificationFeedLink">@if ($item->read){{ $item->label }}@else<strong>{{ $item->label }}</strong>@endif</button>
                        </form>
                        @if ($item->excerpt !== null)<div class="notificationFeedExcerpt">{{ $item->excerpt }}</div>@endif
                    </dd>
                </dl>
            @endforeach
        @endif
        <x-classic.stream-pager :older-url="$olderUrl" :newer-url="$newerUrl" />
        @if ($unreadCount > 0)
            <div class="operation">
                <ul class="moreInfo button">
                    <li>
                        <form method="POST" action="{{ route('notifications.readAll') }}">
                            @csrf
                            <button type="submit" class="input_submit">{{ __('Mark all as read') }}</button>
                        </form>
                    </li>
                </ul>
            </div>
        @endif
        {{-- What arrives here is decided in member config, so the feed carries the way to it.
             OpenPNE 3's parts frame renders its moreInfo option as div.moreInfo > ul.moreInfo,
             after the body; operation is where a form's own buttons go. --}}
        <div class="moreInfo">
            <ul class="moreInfo">
                <li><a href="{{ route('member.config', ['category' => MemberConfigCategory::Notification->value]) }}">{{ __('Notification settings') }}</a></li>
            </ul>
        </div>
    </x-classic.parts>
@endsection
