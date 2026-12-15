<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Decides once, for both surfaces, whether a body's card is drawn on its own or inside its video's
 * frame (docs/internals/link-cards.md, "YouTube videos").
 */
final class BodyAttachments
{
    private const SOURCE_LENGTH = 100;

    /**
     * @return array{linkCard: array<string, mixed>|null, videos: list<array{id: string, start: int|null, url: string, thumbnail: string, source: string, card: array<string, mixed>|null}>}
     */
    public static function for(Model $record, ?Member $viewer): array
    {
        $card = LinkCardSerializer::card($record, $viewer);
        $videos = self::videos($record->getAttribute('body'), $record->getAttribute('format') ?? BodyFormat::Plain);
        $cardVideo = $card === null ? null : YoutubeVideo::fromUrl($card['url']);

        foreach ($videos as $i => $video) {
            if ($cardVideo !== null && $video['id'] === $cardVideo->id) {
                $videos[$i]['card'] = $card;
                $card = null;
                break;
            }
        }

        return ['linkCard' => $card, 'videos' => $videos];
    }

    /**
     * @return list<array{id: string, start: int|null, url: string, thumbnail: string, source: string, card: null}>
     */
    public static function videos(?string $text, BodyFormat $format = BodyFormat::Plain): array
    {
        if (! app(LinkCardSettings::class)->youtubeEmbedEnabled()) {
            return [];
        }

        return array_map(
            static fn (YoutubeVideo $video): array => ['id' => $video->id, 'start' => $video->start, 'url' => $video->watchUrl(), 'thumbnail' => $video->thumbnailUrl(), 'source' => Str::limit($video->source, self::SOURCE_LENGTH), 'card' => null],
            YoutubeVideo::inText($text, $format),
        );
    }
}
