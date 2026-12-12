{{-- $kind 'image' is a picture-only input; 'post' is one that takes any file under PostUpload. A picture's cap is not stated while the browser shrinks an over-cap picture to fit it. --}}
@php($statesImageCap = \App\Files\ImageUploadPolicy::shrink() === null)
@if ($kind === 'image')
    @if ($statesImageCap)<div class="help">{{ __('An image can be up to :size.', ['size' => \App\Files\UploadLimit::label()]) }}</div>@endif
@else
    <div class="help">{{ $statesImageCap
        ? __('A file can be up to :size, and a picture up to :image_size.', ['size' => \App\Files\AttachmentLimit::label(), 'image_size' => \App\Files\UploadLimit::label()])
        : __('A file can be up to :size.', ['size' => \App\Files\AttachmentLimit::label()]) }}</div>
@endif
