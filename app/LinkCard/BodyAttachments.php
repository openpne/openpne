<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Features\Polls\Serializers\PollSerializer;
use App\Models\Member;
use App\Models\Poll;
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
     * @return array{linkCard: array<string, mixed>|null, linkCardControl: array{url: string, link: string, hidden: bool}|null, videos: list<array{id: string, start: int|null, url: string, source: string, title: string|null}>, poll: array<string, mixed>|null, linkedPoll: array<string, mixed>|null}
     */
    public static function for(Model $record, ?Member $viewer): array
    {
        $card = LinkCardSerializer::card($record, $viewer);
        $poll = PollSerializer::of($record, $viewer);
        $linked = $card === null ? null : self::linkedPoll($record, $viewer);
        if ($linked !== null) {
            $card = null;
            // A post that links its own poll has it already.
            $linked = $linked['id'] === ($poll['id'] ?? null) ? null : $linked;
        }
        $videos = self::videos($record->getAttribute('body'), $record->getAttribute('format') ?? BodyFormat::Plain);
        $cardVideo = $card === null ? null : YoutubeVideo::fromUrl($card['url']);

        foreach ($videos as $i => $video) {
            if ($cardVideo !== null && $video['id'] === $cardVideo->id) {
                $videos[$i]['title'] = $card['title'] !== '' ? $card['title'] : null;
                $card = null;
                break;
            }
        }

        return ['linkCard' => $card, 'linkCardControl' => self::control($record, $viewer, $card !== null, $videos), 'videos' => $videos, 'poll' => $poll, 'linkedPoll' => $linked];
    }

    /**
     * Where the author takes the card off or puts it back; null for everyone else, and where neither would change anything.
     *
     * @param  list<array<string, mixed>>  $videos
     * @return array{url: string, link: string, hidden: bool}|null
     */
    private static function control(Model $record, ?Member $viewer, bool $drawn, array $videos): ?array
    {
        if ($viewer === null || (int) $record->getAttribute('member_id') !== (int) $viewer->getKey()) {
            return null;
        }

        $hidden = ! $drawn && $record->hidesLinkCard();
        if (! $drawn && (! $hidden || LinkCardSerializer::card($record, $viewer, evenHidden: true) === null)) {
            return null;
        }

        $link = $record->getRelationValue('linkCard')->url;
        // Taken off while videos were not played here: the player stands in the card's place now.
        if ($hidden && in_array(YoutubeVideo::fromUrl($link)?->id, array_column($videos, 'id'), true)) {
            return null;
        }

        return ['url' => route('linkCard.visibility', ['context' => CardContext::forRecord($record)?->value, 'record' => $record->getKey()]), 'link' => $link, 'hidden' => $hidden];
    }

    /**
     * The poll a card points at, asked for only once the card's own gates have let this reader see it.
     *
     * @return array<string, mixed>|null
     */
    private static function linkedPoll(Model $record, ?Member $viewer): ?array
    {
        $card = $record->getRelationValue('linkCard');

        if ($card?->internal_context !== InternalCardTarget::Poll->value) {
            return null;
        }

        $poll = app(InternalCardResolver::class)->find(InternalCardTarget::Poll, $card->internal_record_id, $viewer);

        return $poll instanceof Poll ? PollSerializer::poll($poll, $viewer, away: true) : null;
    }

    /**
     * @return list<array{id: string, start: int|null, url: string, source: string, title: null}>
     */
    public static function videos(?string $text, BodyFormat $format = BodyFormat::Plain): array
    {
        if (! app(LinkCardSettings::class)->youtubeEmbedEnabled()) {
            return [];
        }

        return array_map(
            static fn (YoutubeVideo $video): array => ['id' => $video->id, 'start' => $video->start, 'url' => $video->watchUrl(), 'source' => Str::limit($video->source, self::SOURCE_LENGTH), 'title' => null],
            YoutubeVideo::inText($text, $format),
        );
    }
}
