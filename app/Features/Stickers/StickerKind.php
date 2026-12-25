<?php

declare(strict_types=1);

namespace App\Features\Stickers;

use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopicComment;
use App\Models\TimelinePost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** That a message was drawn as a sticker, for the MCP tools, where nothing is drawn: the body says what it says. */
enum StickerKind: string
{
    case Words = 'words';
    case Picture = 'picture';

    public static function of(DiaryComment|DirectMessage|GroupEventComment|GroupMessage|GroupTopicComment|TimelinePost $message): ?self
    {
        return match (true) {
            // Its file gone, the message is drawn as its name.
            $message->pictureSticker?->file !== null => self::Picture,
            $message->sticker !== null => self::Words,
            default => null,
        };
    }

    public static function schema(JsonSchema $schema): Type
    {
        return $schema->string()->nullable()
            ->description('null for ordinary words. "words": sent as a sticker of its words, which are the body. "picture": sent as a picture sticker, whose name is the body; the sender picked it and did not type the name.');
    }
}
