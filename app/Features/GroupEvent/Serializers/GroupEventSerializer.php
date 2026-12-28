<?php

namespace App\Features\GroupEvent\Serializers;

use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupEvent\OwnEventParts;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Stickers\SentSticker;
use App\Files\AttachmentShape;
use App\Files\ImageLadder;
use App\Files\PostAttachments;
use App\LinkCard\BodyAttachments;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventCommentImage;
use App\Models\GroupEventImage;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * author is null for a withdrawn member; comment `deletable` is the viewer's permission, computed
 * server-side. Datetimes are ISO strings, the date-only open_date / application_deadline are Y-m-d,
 * and RSVP state is a top-level controller prop.
 */
class GroupEventSerializer
{
    /**
     * Callers eager-load comments_count, the counts of GroupEvent::HEADS and member. openDate is date-only
     * Y-m-d, not an ISO datetime: an ISO midnight rendered in the browser's timezone would shift
     * the date a day west of UTC.
     *
     * @return array{id: int, name: string, commentCount: int, participantCount: int, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, bumpedAt: string, openDate: string, openTime: string|null, part: 'in'|'waiting'|null}
     */
    public static function summary(GroupEvent $event, ?string $part = null): array
    {
        return [
            'id' => $event->getKey(),
            'name' => $event->name,
            'commentCount' => $event->comments_count ?? $event->loadCount('comments')->comments_count,
            'participantCount' => $event->headcount(),
            'author' => self::author($event->member),
            'bumpedAt' => $event->bumped_at->toIso8601String(),
            'openDate' => $event->open_date->format('Y-m-d'),
            'openTime' => $event->open_time,
            'part' => $part,
        ];
    }

    /**
     * openDate and applicationDeadline are date-only Y-m-d strings; createdAt is a real datetime.
     *
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the event's chips, passed rather than read off the model
     * @return array{id: int, name: string, body: string, format: string, bodyHtml: string|null, images: list<array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}>, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, linkCard: array{url: string, title: string, description: string|null, siteName: string|null, domain: string, layout: string, imageUrl: string|null, imageWidth: int|null, imageHeight: int|null, fitSources: list<array{url: string, box: int}>}|null, createdAt: string, editedAt: string|null, reactions: list<array{emoji: string, count: int, mine: bool}>, openDate: string, openDateComment: string, area: string, applicationDeadline: string|null, capacity: int|null, participantCount: int}
     */
    public static function detail(GroupEvent $event, Member $viewer, array $reactions): array
    {
        return [
            'id' => $event->getKey(),
            'name' => $event->name,
            'body' => $event->body,
            // bodyHtml is the server-rendered decoration HTML, null for plain
            // (docs/internals/body-text.md, "Render authority is the server").
            'format' => $event->format->value,
            'bodyHtml' => $event->format === BodyFormat::Plain ? null : BodyRenderer::render($event->body, $event->format)->toHtml(),
            'images' => PostAttachments::partition($event->images)['images']->map([self::class, 'image'])->all(),
            'files' => PostAttachments::partition($event->images)['files']->map([AttachmentShape::class, 'of'])->all(),
            'author' => self::author($event->member),
            ...BodyAttachments::for($event, $viewer),
            'createdAt' => $event->created_at->toIso8601String(),
            'editedAt' => $event->edited_at?->toIso8601String(),
            'reactions' => $reactions,
            'openDate' => $event->open_date->format('Y-m-d'),
            'openTime' => $event->open_time,
            'openDateComment' => $event->open_date_comment ?? '',
            'area' => $event->area ?? '',
            'areaVideos' => BodyAttachments::videos($event->area),
            'applicationDeadline' => $event->application_deadline?->format('Y-m-d'),
            'capacity' => $event->capacity,
            'participantCount' => $event->participantCount(),
        ];
    }

    /**
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the row's chips, passed rather than read off the model so a page costs one grouped read
     * @return array{id: int, number: int, body: string, images: list<array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}>, linkCard: array{url: string, title: string, description: string|null, siteName: string|null, domain: string, layout: string, imageUrl: string|null, imageWidth: int|null, imageHeight: int|null, fitSources: list<array{url: string, box: int}>}|null, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, createdAt: string, deletable: bool, reactions: list<array{emoji: string, count: int, mine: bool}>}
     */
    public static function comment(GroupEventComment $comment, Member $viewer, array $reactions): array
    {
        return [
            'id' => $comment->getKey(),
            'number' => $comment->number,
            'body' => $comment->body,
            ...SentSticker::of($comment),
            'images' => PostAttachments::partition($comment->images)['images']->map([self::class, 'image'])->all(),
            'files' => PostAttachments::partition($comment->images)['files']->map([AttachmentShape::class, 'of'])->all(),
            ...BodyAttachments::for($comment, $viewer),
            'author' => self::author($comment->member),
            'createdAt' => $comment->created_at->toIso8601String(),
            'deletable' => GroupEventAccess::canDeleteComment($comment, $viewer),
            'reactions' => $reactions,
        ];
    }

    /**
     * @param  Collection<int, GroupEventComment>  $comments
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by comment id, as ReactionAggregates answers
     * @return list<array>
     */
    public static function comments(Collection $comments, Member $viewer, array $reactions): array
    {
        return $comments->map(fn (GroupEventComment $comment): array => self::comment($comment, $viewer, $reactions[(int) $comment->getKey()] ?? []))->all();
    }

    /**
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by comment id
     * @return array{comments: list<array>, total: int, page: int, lastPage: int, ascending: bool, hasOlder: bool, hasNewer: bool, olderPage: int|null, newerPage: int|null}
     */
    public static function thread(GroupEventCommentThread $thread, Member $viewer, array $reactions): array
    {
        return [
            'comments' => self::comments($thread->comments, $viewer, $reactions),
            'total' => $thread->total,
            'page' => $thread->page,
            'lastPage' => $thread->lastPage,
            'ascending' => $thread->ascending,
            'hasOlder' => $thread->hasOlder(),
            'hasNewer' => $thread->hasNewer(),
            'olderPage' => $thread->hasOlder() ? $thread->olderPage() : null,
            'newerPage' => $thread->hasNewer() ? $thread->newerPage() : null,
        ];
    }

    /**
     * All sources are FilePolicy-gated; which one a surface takes is docs/internals/images.md,
     * "The two ladders". A row whose File is gone is tolerated defensively.
     *
     * @return array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}
     */
    public static function image(GroupEventImage|GroupEventCommentImage $image): array
    {
        $file = $image->file;

        return [
            'id' => $image->getKey(),
            'url' => $file?->url() ?? '',
            ...ImageLadder::of($file),
        ];
    }

    /**
     * Requires `avatar.file` to be loaded, so serializing a list is not an N+1.
     *
     * @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}
     */
    public static function participant(Member $member): array
    {
        return MemberRefSerializer::ref($member);
    }

    /**
     * @param  LengthAwarePaginator<int, Member>  $paginator
     * @return array{data: list<array>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function participantPaginator(LengthAwarePaginator $paginator): array
    {
        return [
            'data' => array_map(static fn (Member $member): array => [...self::participant($member), 'slotId' => $member->pivot->group_event_slot_id], $paginator->items()),
            'meta' => self::meta($paginator),
        ];
    }

    /**
     * @param  iterable<GroupEvent>  $events
     * @param  array<int, 'in'|'waiting'>  $parts  {@see OwnEventParts}
     * @return list<array>
     */
    public static function summaries(iterable $events, array $parts): array
    {
        $rows = [];
        foreach ($events as $event) {
            $rows[] = self::summary($event, $parts[$event->getKey()] ?? null);
        }

        return $rows;
    }

    /**
     * @param  LengthAwarePaginator<int, GroupEvent>  $paginator
     * @param  array<int, 'in'|'waiting'>  $parts  {@see OwnEventParts}
     * @return array{data: list<array>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function paginator(LengthAwarePaginator $paginator, array $parts): array
    {
        return [
            'data' => self::summaries($paginator->items(), $parts),
            'meta' => self::meta($paginator),
        ];
    }

    /** @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null */
    private static function author(?Member $member): ?array
    {
        return $member === null ? null : MemberRefSerializer::ref($member);
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @return array{currentPage: int, lastPage: int, perPage: int, total: int}
     */
    private static function meta(LengthAwarePaginator $paginator): array
    {
        return [
            'currentPage' => $paginator->currentPage(),
            'lastPage' => $paginator->lastPage(),
            'perPage' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }
}
