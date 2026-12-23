@extends('layouts.classic')

@section('title', __('Edit post'))

@section('content')
    {{-- OpenPNE 3 had no way to edit an activity, so this takes the box + .block shape of the
         confirm page beside it (timeline/delete). --}}
    @include('timeline._stylesheets')
    <x-classic.parts id="timeline_edit" name="box" :title="__('Edit post')">
        <div class="block">
            <form method="POST" action="{{ route('timeline.update', $post) }}" class="timeline-edit-form"
                  data-timeline-mention data-mention-candidates-url="{{ route('timeline.mention_candidates') }}" data-mention-label="{{ __('Mention candidates') }}">
                @csrf
                @include('timeline._mention-draft', ['storedMentions' => $post->mentions])
                <textarea name="body" rows="4" required aria-label="{{ __('Body') }}">{{ old('body', $post->body) }}</textarea>
                @foreach ($errors->all() as $error)
                    <p role="alert">{{ $error }}</p>
                @endforeach
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        <li><a href="{{ route('timeline.show', $post->in_reply_to_id ?? $post->getKey()) }}">{{ __('Cancel') }}</a></li>
                    </ul>
                </div>
            </form>
            @include('timeline._mention-picker')
        </div>
    </x-classic.parts>
@endsection
