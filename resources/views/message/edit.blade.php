@extends('layouts.classic')

@section('title', __('Edit draft'))

@section('content')
    {{-- OpenPNE 3 re-renders the compose template for a draft (executeEdit setTemplate('sendToFriend')),
         so composing and re-editing share one parts id. --}}
    <x-classic.parts id="formMessage" name="form" :title="__('Edit draft')">
        <form method="POST" action="{{ route('message.draft.update', ['message' => $draft->getKey()]) }}" enctype="multipart/form-data">
            @csrf
            <x-classic.required-notice />
            <table>
                @if ($recipient)
                    <tr>
                        <th><label>{{ __('Photo') }}</label></th>
                        <td><a href="{{ route('member.profile.show', $recipient) }}"><x-classic.image :file="$recipient->avatarFile()" :size="76" :alt="$recipient->name" /></a></td>
                    </tr>
                    <tr>
                        <th><label>{{ __('Recipient') }}</label></th>
                        <td><a href="{{ route('member.profile.show', $recipient) }}">{{ $recipient->name }}</a><x-classic.ai-mark :is-ai="$recipient->isAiAccount()" /></td>
                    </tr>
                @endif
                @include('message._fields', ['subject' => $draft->subject, 'body' => $draft->body])
                @if ($draft->files->isNotEmpty())
                    <tr>
                        <th><label>{{ __('Current attachments') }}</label></th>
                        <td>
                            <ul class="photo">
                                @foreach ($draft->files as $image)
                                    @continue($image->file === null)
                                    <li>
                                        @if (\App\Files\FileResponse::isRaster($image->file))
                                            <img src="{{ $image->file->thumbnailUrl(120, 120) }}" alt="{{ __('Image') }} {{ $image->number }}">
                                        @else
                                            <a href="{{ $image->file->url() }}">{{ $image->file->original_filename ?? __('File') }}</a>
                                        @endif
                                        <label><input type="checkbox" name="remove_images[]" value="{{ $image->id }}"> {{ __('Delete') }}</label>
                                    </li>
                                @endforeach
                            </ul>
                        </td>
                    </tr>
                @endif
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
