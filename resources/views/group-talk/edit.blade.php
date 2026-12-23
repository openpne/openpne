@extends('layouts.classic')

@section('title', __('Edit message'))

@section('content')
    {{-- The same shape as timeline/edit, which OpenPNE 3 had no counterpart of. --}}
    @include('timeline._stylesheets')
    @php($place = route('group.talk.show', ['group' => $group, 'm' => $message->getKey()]).'#timeline-'.$message->getKey())
    <x-classic.parts id="group_talk_edit" name="box" :title="__('Edit message')">
        <div class="block">
            <form method="POST" action="{{ route('group.talk.update', ['group' => $group, 'message' => $message]) }}" class="timeline-edit-form"
                  data-timeline-mention data-mention-candidates-url="{{ route('group.talk.mention_candidates', $group) }}" data-mention-label="{{ __('Mention candidates') }}">
                @csrf
                @include('timeline._mention-draft', ['storedMentions' => $message->mentions])
                <textarea name="body" rows="6" @required($message->images->isEmpty()) aria-label="{{ __('Message') }}">{{ old('body', $message->body) }}</textarea>
                @foreach ($errors->all() as $error)
                    <p role="alert">{{ $error }}</p>
                @endforeach
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        <li><a href="{{ $place }}">{{ __('Cancel') }}</a></li>
                    </ul>
                </div>
            </form>
            @include('timeline._mention-picker')
        </div>
    </x-classic.parts>
@endsection
