@extends('layouts.classic')

@section('title', __('Files'))

@section('content')
    <x-classic.parts id="uploadFileForm" :title="__('Upload a file')">
        <div class="block">
            <form method="POST" action="{{ route('upload_file.store') }}" enctype="multipart/form-data">
                @csrf
                <p><input type="file" class="input_file" name="file" id="upload_file_input" aria-label="{{ __('File') }}" required></p>
                @error('file')<p class="error">{{ $message }}</p>@enderror
                @include('partials.classic-upload-limit', ['kind' => 'post'])
                @include('partials.classic-image-shrink')
                <p><input type="submit" class="input_submit" value="{{ __('Upload') }}"></p>
            </form>
            <p class="help">{{ __('Paste the URL into a post to share the file. Any signed-in member who has the URL can open it.') }}</p>
        </div>
    </x-classic.parts>

    <x-classic.parts id="uploadFileList" :title="__('Files')">
        @if ($files->isEmpty())
            <p>{{ __('No files yet.') }}</p>
        @else
            <x-classic.pager :paginator="$files" />
            <table class="uploadFileList">
                @foreach ($rows as $row)
                    <tr id="upload-file-{{ $row['id'] }}" @class(['uploaded' => $row['id'] === $uploaded])>
                        <td>
                            <p class="fileName">@if ($row['id'] === $uploaded)<strong>{{ __('Just uploaded') }}</strong> @endif{{ $row['name'] }} ({{ \Illuminate\Support\Number::fileSize($row['size'], maxPrecision: 1) }})@if ($row['createdAt'] !== null) {{ \App\Support\LocalizedDate::dateTime(\Illuminate\Support\Carbon::parse($row['createdAt'])) }}@endif</p>
                            <p>
                                <input type="text" class="input_text" readonly value="{{ $row['url'] }}" aria-label="{{ __('URL of :name', ['name' => $row['name']]) }}" data-select-on-focus>
                                <button type="button" class="input_submit" data-copy-url="{{ $row['url'] }}" hidden>{{ __('Copy URL') }}</button>
                                <span class="copyStatus" role="status"></span>
                            </p>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('upload_file.destroy', ['file' => $row['id']]) }}" data-confirm="{{ __('Delete :name? Links to it will stop working.', ['name' => $row['name']]) }}">
                                @csrf
                                @method('DELETE')
                                <input type="submit" class="input_submit" value="{{ __('Delete') }}" aria-label="{{ __('Delete :name', ['name' => $row['name']]) }}">
                            </form>
                        </td>
                    </tr>
                @endforeach
            </table>
            <x-classic.pager :paginator="$files" />
        @endif
    </x-classic.parts>
    @php($uploadFileStrings = ['copied' => __('URL copied.'), 'failed' => __('The URL could not be copied.')])
    <script type="application/json" id="upload-file-strings">@json($uploadFileStrings, JSON_HEX_TAG | JSON_HEX_AMP)</script>
    @vite('resources/js/upload-file-classic.ts')
@endsection
