{{-- Up to MAX_IMAGES file inputs for attaching pictures or files to a message. The enclosing <form>
     must carry enctype="multipart/form-data". --}}
@include('partials.classic-image-shrink')
<tr>
    <th><label>{{ __('Attachments') }}</label></th>
    <td>
        @for ($i = 0; $i < \App\Files\PostImages::MAX_IMAGES; $i++)
            <p><input type="file" name="images[]" aria-label="{{ __('Attachment :n', ['n' => $i + 1]) }}"></p>
        @endfor
        @include('partials.classic-upload-limit', ['kind' => 'post'])
        @php($imageError = collect($errors->messages())->keys()->first(fn ($key) => str_starts_with($key, 'images')))
        @if ($imageError)<p class="error">{{ $errors->first($imageError) }}</p>@endif
    </td>
</tr>
