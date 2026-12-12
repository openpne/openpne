{{-- $kind 'image' is a picture-only input; 'post' is one that takes any file under PostUpload. --}}
<div class="help">{{ $kind === 'image'
    ? __('An image can be up to :size.', ['size' => \App\Files\UploadLimit::label()])
    : __('A file can be up to :size, and a picture up to :image_size.', ['size' => \App\Files\AttachmentLimit::label(), 'image_size' => \App\Files\UploadLimit::label()]) }}</div>
