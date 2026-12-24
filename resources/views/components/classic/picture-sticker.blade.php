{{-- A registered sticker, in the place of the words that name it. --}}
@props(['message'])
<img class="pictureSticker" style="max-width: 160px; max-height: 160px" src="{{ $message->pictureSticker->file->thumbnailUrl(320, 320) }}" alt="{{ $message->body }}">
