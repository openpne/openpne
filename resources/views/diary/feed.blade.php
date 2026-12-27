@extends('layouts.classic')

@php
    $title = match (true) {
        $variant === 'friends' => __('%Diaries% of %My_friends%'),
        $variant === 'search' && $hasKeyword => __('Search Results'),
        default => __('Recently Posted %Diaries%'),
    };
@endphp

@section('title', $title)

@section('content')
    @if ($searchable)
        <x-classic.parts id="diarySearchFormLine" name="searchFormLine">
            <form method="GET" action="{{ route('diary.search') }}">
                <p class="form">
                    <input id="keyword" type="text" class="input_text" name="keyword" size="30" aria-label="{{ __('Keyword') }}" value="{{ $keyword }}">
                    <input type="submit" class="input_submit" value="{{ __('Search') }}">
                </p>
            </form>
        </x-classic.parts>
    @endif

    @if ($diaries->isEmpty())
        {{-- OpenPNE 3 listSuccess.php swaps the result list for a plain box once the pager is empty. --}}
        <x-classic.parts id="diaryList" name="box" :title="$title">
            @if ($diaries instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                <div class="body">{{ $hasKeyword ? __('Your search ":keyword" did not match any %diaries%.', ['keyword' => $keyword]) : __('There are no %diaries%.') }}</div>
            @else
                {{-- A cursor whose rows are gone since is not an empty feed, and still needs its way back to the head. --}}
                <div class="body">{{ $newerUrl !== null ? __('No older %diary% entries.') : __('There are no %diaries%.') }}</div>
                <x-classic.stream-pager :older-url="null" :newer-url="$newerUrl" />
            @endif
        </x-classic.parts>
    @elseif ($variant === 'friends')
        {{-- listFriendSuccess.php renders the recentList skin: one dl per entry, datetime in the dt
             and op_diary_link_to_show in the dd. Neither the author photo nor the body excerpt the
             all-member feed carries appears here. --}}
        <x-classic.parts id="diary_feed" name="recentList" :hand-written="true" :title="$title">
            @include('diary._feed-pager')
            @foreach ($diaries as $entry)
                <dl>
                    <dt>{{ \App\Support\LocalizedDate::dateTime($entry->created_at) }}</dt>
                    {{-- op_diary_link_to_show with withName: the author trails the link, outside it. --}}
                    <dd><a href="{{ \App\Features\Diary\DiaryTitle::showUrl($entry) }}">{{ \App\Features\Diary\DiaryTitle::withCount($entry) }}</a> ({{ $entry->member->name }}<x-classic.ai-mark :is-ai="$entry->member->isAiAccount()" />)@if ($entry->pictures_count > 0) <x-diary.image-icon />@endif</dd>
                </dl>
            @endforeach
            @include('diary._feed-pager')
        </x-classic.parts>
    @else
        {{-- listSuccess.php renders the searchResultList skin but hand-writes the band rather than
             calling _partsSearchResultList.php, and it diverges from that partial: the photo cell
             carries no "Details" link, rowspan is fixed at 4, and the closing tr.operation pairs the
             datetime with the entry link. Kept hand-written here for the same reason — folding these
             differences into <x-classic.search-result-list> would parameterise the shared partial for
             a single caller. --}}
        <x-classic.parts id="diary_feed" name="searchResultList" :hand-written="true" :title="$title">
            @include('diary._feed-pager')
            <div class="block">
                @foreach ($diaries as $entry)
                    @php($url = route('diary.show', $entry))
                    <div class="ditem"><div class="item"><table><tbody>
                        <tr>
                            <td rowspan="4" class="photo"><a href="{{ $url }}"><x-classic.image :file="$entry->member->avatarFile()" :size="76" :alt="$entry->member->name" /></a></td>
                            <th>{{ __('%Nickname%') }}</th><td>{{ $entry->member->name }}<x-classic.ai-mark :is-ai="$entry->member->isAiAccount()" /></td>
                        </tr>
                        <tr>
                            {{-- OpenPNE 3 prints the title unlinked; the photo cell and the
                                 operation row carry the two links to the diary. --}}
                            <th>{{ __('Title') }}</th><td>{{ \App\Features\Diary\DiaryTitle::withCount($entry) }}@if ($entry->pictures_count > 0) <x-diary.image-icon />@endif</td>
                        </tr>
                        <tr>
                            <th>{{ __('Body') }}</th><td>{{ \App\Support\BodyRenderer::excerpt($entry->body, $entry->format) }}</td>
                        </tr>
                        <tr class="operation">
                            <th>{{ __('Created At') }}</th><td><span class="text">{{ \App\Support\LocalizedDate::dateTime($entry->created_at) }}</span> <span class="moreInfo"><a href="{{ $url }}">{{ __('View this %diary%') }}</a></span></td>
                        </tr>
                    </tbody></table></div></div>
                @endforeach
            </div>
            @include('diary._feed-pager')
        </x-classic.parts>
    @endif
@endsection
