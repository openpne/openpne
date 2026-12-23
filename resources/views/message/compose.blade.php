@extends('layouts.classic')

@section('title', __('Compose Message'))

@section('content')
    <x-classic.parts id="formMessage" name="form" :title="__('Compose Message')">
        <form method="POST" action="{{ route('message.compose.store') }}" enctype="multipart/form-data">
                @csrf
            <input type="hidden" name="to" value="{{ $recipient->getKey() }}">
            @isset($parentId)<input type="hidden" name="parent_id" value="{{ $parentId }}">@endisset
            @isset($threadId)<input type="hidden" name="thread_id" value="{{ $threadId }}">@endisset
            <x-classic.required-notice />
            <table>
                <tr>
                    <th><label>{{ __('Photo') }}</label></th>
                    <td><a href="{{ route('member.profile.show', $recipient) }}"><x-classic.image :file="$recipient->avatar?->file" :size="76" :alt="$recipient->name" /></a></td>
                </tr>
                <tr>
                    <th><label>{{ __('Recipient') }}</label></th>
                    <td><a href="{{ route('member.profile.show', $recipient) }}">{{ $recipient->name }}</a><x-classic.ai-mark :is-ai="$recipient->isAiAccount()" /></td>
                </tr>
                @include('message._fields', ['subject' => $subject ?? '', 'body' => $body ?? ''])
                @include('message._image_fields')
            </table>
            <div class="operation">
                <ul class="moreInfo button">
                    <li><button type="submit" name="action" value="send" class="input_submit">{{ __('Send') }}</button></li>
                    <li><button type="submit" name="action" value="draft" class="input_submit">{{ __('Save as draft') }}</button></li>
                </ul>
            </div>
        </form>
    </x-classic.parts>
@endsection
