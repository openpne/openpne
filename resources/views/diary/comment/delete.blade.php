@extends('layouts.classic')

@section('title', __('Delete the comment'))

@section('content')
    <x-classic.parts id="diary_comment_delete" name="box" :hand-written="true" :title="__('Delete the comment')">
        <div class="block">
            <p>{{ __('Do you really want to delete this comment?') }}</p>
            <blockquote class="commentPreview">@if ($comment->pictureSticker?->file)<x-classic.picture-sticker :message="$comment" />@else{{ $comment->body }}@endif</blockquote>
            <form method="POST" action="{{ route('diary.comment.delete', $comment) }}">
                @csrf
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Delete') }}"></li>
                    </ul>
                </div>
            </form>
        </div>
    </x-classic.parts>
    <x-classic.history-back :fallback="route('diary.show', $comment->diary)" />
@endsection
