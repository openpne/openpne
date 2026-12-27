<?php

declare(strict_types=1);

namespace App\Features\Stickers;

use App\Models\Concerns\HasSticker;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopicComment;
use App\Models\Sticker;
use App\Models\TimelinePost;
use Illuminate\Validation\ValidationException;

/** The sticker of a row that may be sent as one ({@see HasSticker}): how it is stored and what a page draws of it. */
final class SentSticker
{
    /**
     * For the row's insert, inside its transaction: a picture is kept in place until that commits.
     *
     * @return array{sticker: string|null, sticker_id: int|null}
     *
     * @throws ValidationException when the picture was deleted since it was picked
     */
    public static function columns(StickerLook|Sticker|null $sticker): array
    {
        if ($sticker instanceof Sticker) {
            PictureSticker::hold($sticker);
        }

        return [
            'sticker' => $sticker instanceof StickerLook ? $sticker->value : null,
            'sticker_id' => $sticker instanceof Sticker ? (int) $sticker->getKey() : null,
        ];
    }

    /**
     * A page of rows loads `pictureSticker.file` first.
     *
     * @return array{sticker: string|null, stickerPicture: array{fitSources: list<array{url: string, box: int}>, animatedSources: list<array{url: string, box: int}>, width: int|null, height: int|null}|null}
     */
    public static function of(DiaryComment|DirectMessage|GroupEventComment|GroupMessage|GroupTopicComment|TimelinePost $row): array
    {
        return [
            'sticker' => $row->sticker,
            'stickerPicture' => PictureSticker::drawn($row->pictureSticker),
        ];
    }
}
