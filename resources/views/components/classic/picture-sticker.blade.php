{{-- A registered sticker, in the place of the words that name it. --}}
@props(['message'])
<img class="pictureSticker" style="max-width: 160px; max-height: 160px; vertical-align: top" src="{{ \App\Features\Stickers\PictureSticker::still($message->pictureSticker) }}" alt="{{ $message->body }}">
