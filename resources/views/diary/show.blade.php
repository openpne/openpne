@extends('layouts.classic')

@section('title', \App\Features\Diary\DiaryTitle::label($diary))

@section('sidemenu')
    <x-diary.sidemenu :member="$diary->member" :year="$diary->created_at->year" :month="$diary->created_at->month" />
@endsection

@section('content')
    <x-classic.parts id="diary_show" name="diaryDetailBox" :hand-written="true">
        {{-- OpenPNE 3 showSuccess.php heads the box with the author, not the entry title (that sits
             in the dd), and keeps the diary's effective audience beside it in the .public hook. --}}
        <x-slot:heading>
            <h3>{{ __('%Diary% of :name', ['name' => \App\Features\Member\MemberDisplayName::of($diary->member)]) }}</h3>
            <p class="public">({{ __($diary->visibility->label()) }})</p>
        </x-slot:heading>

        @if ($previousDiary || $nextDiary)
            <div class="block prevNextLinkLine">
                @if ($previousDiary)
                    <p class="prev"><a href="{{ route('diary.show', $previousDiary) }}">{{ __('Previous %Diary%') }}</a></p>
                @endif
                @if ($nextDiary)
                    <p class="next"><a href="{{ route('diary.show', $nextDiary) }}">{{ __('Next %Diary%') }}</a></p>
                @endif
            </div>
        @endif

        {{-- The entry itself is a one-row dl: the stacked timestamp in the dt column, title and
             body in the dd, images ahead of the body text. --}}
        <dl>
            <dt>@foreach (\App\Support\LocalizedDate::dateTimeLines($diary->created_at) as $line)@if (! $loop->first)<br />@endif{{ $line }}@endforeach</dt>
            <dd>
                @if (\App\Features\Diary\DiaryTitle::own($diary) !== '')
                    <div class="title">
                        <p class="heading">{{ $diary->title }}</p>
                    </div>
                @endif
                <div class="body">
                    @include('group-topic._images', ['images' => $diary->images])
                    @include('group-topic._files', ['images' => $diary->images])
                    <x-classic.body-with-cards :record="$diary" />
                </div>
                <x-classic.reactions :item="$diary" :chips="$diaryReactions" :friends="$diaryFriendReactors" :vocabulary="$reactionVocabulary" route="diary.reactions" :params="$diary" :can-react="true" :can-list="true" />
            </dd>
        </dl>

        @if ($diary->member->is(auth()->user()))
            <div class="operation">
                <form action="{{ route('diary.edit', $diary) }}">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Edit this %diary%') }}"></li>
                    </ul>
                </form>
            </div>
        @elseif (auth()->user() !== null && \App\Features\Post\PostAccess::canDelete(auth()->user(), $diary))
            <div class="operation">
                <form action="{{ route('diary.delete.show', $diary) }}">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Delete') }}"></li>
                    </ul>
                </form>
            </div>
        @endif
    </x-classic.parts>

    @if ($thread->total > 0)
        <x-classic.parts id="diary_comment_list" name="commentList" :hand-written="true" :title="__('Comments')">
            @if ($thread->offersSizeSwitch())
                <div class="pagerRelative">
                    @foreach ($thread->otherSizes() as $n)
                        <a href="{{ $thread->link(1, $n, $thread->ascending) }}">{{ __('View :count per page', ['count' => $n]) }}</a>
                    @endforeach
                    @if ($thread->hasPages())
                        @if ($thread->ascending)
                            <a href="{{ $thread->link(1, $thread->size, false) }}">{{ __('View Latest') }}</a>
                        @else
                            <a href="{{ $thread->link(1, $thread->size, true) }}">{{ __('View Oldest First') }}</a>
                        @endif
                    @endif
                </div>
            @endif

            {{-- Older/Newer follow comment age, so they read the same in either order. --}}
            @if ($thread->hasPages())
                <div class="pagerRelative">
                    @if ($thread->hasOlder())
                        <p class="prev"><a href="{{ $thread->link($thread->olderPage(), $thread->size, $thread->ascending) }}">{{ __('Older') }}</a></p>
                    @endif
                    <p class="number">{{ __('No. :first - :last', ['first' => $thread->firstNumber(), 'last' => $thread->lastNumber()]) }}</p>
                    @if ($thread->hasNewer())
                        <p class="next"><a href="{{ $thread->link($thread->newerPage(), $thread->size, $thread->ascending) }}">{{ __('Newer') }}</a></p>
                    @endif
                </div>
            @endif

            @foreach ($thread->comments as $comment)
                <dl id="comment-{{ $comment->getKey() }}">
                    {{-- XDateTimeJaBr, as the entry's own dt: year / date / time stacked. --}}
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
                                @if (\App\Features\Post\PostAccess::offersDelete(auth()->user(), $comment))
                                    <a href="{{ route('diary.comment.delete.show', $comment) }}">{{ __('Delete') }}</a>
                                @endif
                            </p>
                        </div>
                        {{-- diaryComment/_list.php puts the photos inside div.body, above the text. --}}
                        <div class="body">
                            @include('group-topic._images', ['images' => $comment->images])
                            @include('group-topic._files', ['images' => $comment->images])
                            <p class="text">@if ($comment->pictureSticker?->file)<x-classic.picture-sticker :message="$comment" />@else<x-user-text :value="$comment->body" />@endif</p>
                            <x-link-card :record="$comment" />
                        </div>
                        <x-classic.reactions :item="$comment" :chips="$commentReactions[$comment->getKey()] ?? []" :friends="$commentFriendReactors[$comment->getKey()] ?? []" :vocabulary="$reactionVocabulary" route="diary.comment.reactions" :params="$comment" :can-react="true" :can-list="true" />
                    </dd>
                </dl>
            @endforeach
        </x-classic.parts>
    @endif

    {{-- OpenPNE 3 showSuccess.php wraps the comment form in `if ($myMemberId)`: the thread stays
         readable to a guest on a web-public entry, commenting does not. --}}
    @auth
    <x-classic.parts id="formDiaryComment" name="form" :title="__('Post a comment')">
        <form method="POST" action="{{ route('diary.comment.store', $diary) }}" enctype="multipart/form-data">
            @csrf
            {{-- OpenPNE 3's form parts renders its `body` option as a .block inside the form tag. --}}
            @if ($diary->visibility === \App\Support\Visibility::Open)
                <div class="block">{{ __('Your comment is visible to everyone on the web.') }}</div>
            @endif
            <x-classic.required-notice />
            <table>
                <tr>
                    <th><label for="diary_comment_body">{{ __('Comment') }} <x-classic.required-mark /></label></th>
                    <td>
                        <textarea id="diary_comment_body" name="body" rows="8" cols="40" required>{{ old('body') }}</textarea>
                        @error('body')<p class="error">{{ $message }}</p>@enderror
                    </td>
                </tr>
                <x-classic.photo-rows name="diary_comment" />
            </table>
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Post') }}"></li>
                </ul>
            </div>
        </form>
    </x-classic.parts>
    @endauth

    @if (isset($reactionVocabulary) && auth()->check() && \App\Support\Feature::Reactions->enabled())
        @include('reactions._classic-scripts')
    @endif

    {{-- Back to the author's diary list. --}}
    <x-classic.parts id="lineLinkToDiaryMemberList" name="line">
        <a href="{{ route('diary.list_member', $diary->member) }}">{{ __('%Diaries% of :name', ['name' => $diary->member->name]) }}</a>
    </x-classic.parts>
@endsection
