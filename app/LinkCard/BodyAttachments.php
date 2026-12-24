<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Features\Polls\Serializers\PollSerializer;
use App\Jobs\SyncLinkCard;
use App\Models\Concerns\CarriesLinkCards;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\Poll;
use App\Support\BodyFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Decides once, for both surfaces, whether a body's card is drawn on its own or inside its video's
 * frame (docs/internals/link-cards.md, "YouTube videos").
 */
final class BodyAttachments
{
    private const SOURCE_LENGTH = 100;

    private const NOTHING = ['linkCard' => null, 'linkCardControl' => null, 'linkedPoll' => null, 'isTakenOff' => false];

    /**
     * `bodyParts` is there for a long body alone: null where the body is drawn whole, and otherwise the body cut at what is
     * drawn in it, those cards, videos and polls then being in no other field
     * (docs/internals/link-cards.md, "Several cards in a long body").
     *
     * @return array{linkCard: array<string, mixed>|null, linkCardControl: array{url: string, link: string, hidden: bool}|null, videos: list<array{id: string, start: int|null, url: string, source: string, title: string|null}>, poll: array<string, mixed>|null, linkedPoll: array<string, mixed>|null, bodyParts?: list<array{body: string, bodyHtml: string|null, linkCard: array<string, mixed>|null, linkCardControl: array{url: string, link: string, hidden: bool}|null, videos: list<array<string, mixed>>, linkedPoll: array<string, mixed>|null}>|null}
     */
    public static function for(Model $record, ?Member $viewer): array
    {
        $videos = array_column(self::videos($record->getAttribute('body'), $record->getAttribute('format') ?? BodyFormat::Plain), null, 'id');
        $parts = null;
        $placed = [];
        $isStoodFor = false;
        if ($record instanceof CarriesLinkCards) {
            [$parts, $placed, $isStoodFor] = self::parts($record, $viewer, $videos);
        }

        $first = $isStoodFor || $record->getAttribute('link_card_id') === null ? null : $record->getRelationValue('linkCard');
        $drawn = $first instanceof LinkCard ? self::draw($record, new AttachedCard($first, $record->hidesLinkCard()), $viewer, $videos) : self::NOTHING;

        // After the linked ones, so that a page reads the votes of them all at once.
        $poll = PollSerializer::of($record, $viewer);
        $polls = [$poll['id'] ?? null];
        $once = static function (?array $linked) use (&$polls): ?array {
            // A post that links its own poll has it already.
            if ($linked === null || in_array($linked['id'], $polls, true)) {
                return null;
            }
            $polls[] = $linked['id'];

            return $linked;
        };
        if ($parts !== null) {
            // A video's title may come from the card of another line, or of the first link.
            $parts = array_map(static fn (array $part): array => ['linkedPoll' => $once($part['linkedPoll']), 'videos' => array_values(array_intersect_key($videos, array_flip($part['videos'])))] + $part, $parts);
        }

        return ['linkCard' => $drawn['linkCard'], 'linkCardControl' => $drawn['linkCardControl'], 'videos' => array_values(array_diff_key($videos, $placed)), 'poll' => $poll, 'linkedPoll' => $once($drawn['linkedPoll'])]
            + ($record instanceof CarriesLinkCards ? ['bodyParts' => $parts] : []);
    }

    /**
     * The card for $link as the author's page draws it, wherever in the body it stands.
     *
     * @return array{linkCard: array<string, mixed>|null, linkCardControl: array<string, mixed>|null}
     */
    public static function cardAt(string $link, Model $record, Member $author): array
    {
        $all = self::for($record, $author);
        $place = array_find([$all, ...$all['bodyParts'] ?? []], static fn (array $place): bool => ($place['linkCardControl']['link'] ?? null) === $link);

        return ['linkCard' => $place['linkCard'] ?? null, 'linkCardControl' => $place['linkCardControl'] ?? null];
    }

    /**
     * @param  array<string, array<string, mixed>>  $videos  by their IDs, as a part names them
     * @return array{non-empty-list<array<string, mixed>>|null, array<string, true>, bool} the parts, the videos in them, and whether
     *                                                                                     the first link's card has no place under the body: it is at a line, or a line has a card, one taken off included
     */
    private static function parts(Model&CarriesLinkCards $record, ?Member $viewer, array &$videos): array
    {
        $body = (string) $record->getAttribute('body');
        if (! BodyParts::mayHaveOne($body)) {
            return [null, [], false];
        }

        $format = $record->getAttribute('format');
        $cut = BodyParts::of($body, $format);
        $cards = $record->attachedCards();
        $parts = [];
        $from = 0;
        $placed = [];
        $lines = 0;
        $isStoodFor = false;
        $add = static function (string $text, array $drawn = []) use (&$parts, $format): void {
            if ($text !== '' || $drawn !== []) {
                $isPlain = $format === BodyFormat::Plain;
                $parts[] = [...self::NOTHING, 'videos' => [], ...$drawn, 'body' => $isPlain ? $text : '', 'bodyHtml' => $isPlain || $text === '' ? null : $text];
            }
        };

        foreach ($cut->lines() as $at => $url) {
            if ($url === null) {
                continue;
            }
            $video = YoutubeVideo::fromUrl($url)?->id;
            $here = isset($videos[$video ?? '']) && ! isset($placed[$video]) ? [$video] : [];
            // One taken off can be held past the tenth line, and has no place there.
            $attached = $lines < SyncLinkCard::MOST_CARDS ? ($cards[$url] ?? null) : null;
            $lines += $attached === null ? 0 : 1;
            // A line has its card once: the same address further down stays a link.
            unset($cards[$url]);
            $drawn = $attached === null ? self::NOTHING : self::draw($record, $attached, $viewer, $videos);
            $isCard = $drawn['linkCard'] !== null || $drawn['linkCardControl'] !== null;
            $isStoodFor = $isStoodFor || $isCard || $drawn['isTakenOff'] || $attached?->card->id === $record->getAttribute('link_card_id');

            if ($isCard) {
                $add($cut->text($from, $at - 1));
                $add($cut->text($at, $at), $drawn);
                $from = $at + 1;
            } elseif ($here !== [] || $drawn['linkedPoll'] !== null) {
                // A video and a poll stand under their link, which leads to more than they show.
                $add($cut->text($from, $at));
                $add('', ['videos' => $here] + $drawn);
                $from = $at + 1;
                $placed += array_fill_keys($here, true);
            }
        }
        if ($parts === []) {
            return [null, [], $isStoodFor];
        }
        $add($cut->text($from, count($cut->lines()) - 1));

        return [array_map(static fn (array $part): array => Arr::except($part, 'isTakenOff'), $parts), $placed, $isStoodFor];
    }

    /**
     * One card, or what is drawn in its place: the frame of its video, which takes its title, or its poll.
     *
     * @param  array<string, array<string, mixed>>  $videos  by their IDs, those the body plays, here or elsewhere
     * @return array{linkCard: array<string, mixed>|null, linkCardControl: array{url: string, link: string, hidden: bool}|null, linkedPoll: array<string, mixed>|null, isTakenOff: bool}
     */
    private static function draw(Model $record, AttachedCard $attached, ?Member $viewer, array &$videos): array
    {
        $shape = LinkCardSerializer::shape($record, $attached->card, $viewer);
        if ($shape === null) {
            return self::NOTHING;
        }

        if (! $attached->hidden) {
            $poll = self::linkedPoll($attached->card, $viewer);
            if ($poll !== null) {
                return ['linkedPoll' => $poll] + self::NOTHING;
            }
        }

        $video = YoutubeVideo::fromUrl($attached->card->url)?->id;
        if (isset($videos[$video ?? ''])) {
            // One taken off while videos were not played here has no way back: the player stands in the card's place now.
            if (! $attached->hidden) {
                $videos[$video]['title'] ??= $shape['title'] !== '' ? $shape['title'] : null;
            }

            return self::NOTHING;
        }

        return [
            'linkCard' => $attached->hidden ? null : $shape,
            'linkCardControl' => self::isAuthor($record, $viewer)
                ? ['url' => route('linkCard.visibility', ['context' => CardContext::forRecord($record)?->value, 'record' => $record->getKey()]), 'link' => $attached->card->url, 'hidden' => $attached->hidden]
                : null,
            'linkedPoll' => null,
            'isTakenOff' => $attached->hidden,
        ];
    }

    private static function isAuthor(Model $record, ?Member $viewer): bool
    {
        return $viewer !== null && (int) $record->getAttribute('member_id') === (int) $viewer->getKey();
    }

    /**
     * The poll a card points at, asked for only once the card's own gates have let this reader see it.
     *
     * @return array<string, mixed>|null
     */
    private static function linkedPoll(LinkCard $card, ?Member $viewer): ?array
    {
        if ($card->internal_context !== InternalCardTarget::Poll->value) {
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
