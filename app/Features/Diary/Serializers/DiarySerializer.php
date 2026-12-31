<?php

namespace App\Features\Diary\Serializers;

use App\Database\StoredTime;
use App\Features\Diary\DiaryCommentThread;
use App\Features\Diary\DiaryTitle;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Post\PostAccess;
use App\Features\Stickers\SentSticker;
use App\Files\AttachmentShape;
use App\Files\ImageLadder;
use App\Files\PostAttachments;
use App\LinkCard\BodyAttachments;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryCommentImage;
use App\Models\DiaryImage;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * `title` is the author's own, '' for none; what names the entry on a page is `label`.
 * `visibility` is always a string slug, never the raw int: Open is 0 and reads as falsy in JS.
 */
class DiarySerializer
{
    /**
     * @return array{id: int, title: string, label: string, excerpt: string, visibility: string, commentCount: int, hasImages: bool, thumbnails: list<string>, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}, createdAt: string}
     */
    public static function summary(Diary $diary): array
    {
        return [
            'id' => $diary->getKey(),
            'title' => DiaryTitle::own($diary),
            'label' => DiaryTitle::label($diary),
            'excerpt' => DiaryTitle::excerpt($diary),
            'visibility' => $diary->visibility->slug(),
            // List/feed callers eager-load the counts; a single route-bound diary lazy-loads them
            // here so the values are never silently zero.
            'commentCount' => $diary->comments_count ?? $diary->loadCount('comments')->comments_count,
            'hasImages' => ($diary->pictures_count ?? $diary->loadCount('pictures')->pictures_count) > 0,
            // An unloaded relation yields [] rather than a query per row, nested file guard included.
            'thumbnails' => $diary->relationLoaded('images')
                ? PostAttachments::partition($diary->images->filter(fn (DiaryImage $image): bool => $image->relationLoaded('file')))['images']
                    ->map(fn (DiaryImage $image): ?string => $image->file?->thumbnailUrl(120, 120, square: true))
                    ->filter()->values()->all()
                : [],
            'author' => MemberRefSerializer::ref($diary->member),
            'createdAt' => $diary->created_at->toIso8601String(),
        ];
    }

    /**
     * A comment-history row: the date it shows is the one the list is ordered by, its last comment
     * by someone other than the owner, read off DiaryCommentHistory's `last_comment_time`.
     *
     * @return array{id: int, title: string, label: string, excerpt: string, visibility: string, commentCount: int, hasImages: bool, thumbnails: list<string>, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}, createdAt: string}
     */
    public static function commented(Diary $diary): array
    {
        return [...self::summary($diary), 'createdAt' => StoredTime::parse($diary->last_comment_time)->toIso8601String()];
    }

    /**
     * detail is a superset of summary (the React DiaryDetail extends DiarySummary): it carries the
     * full images plus hasImages, so a caller typed on either shape reads consistent data.
     *
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the row's chips, passed rather than read off the model so a page costs one grouped read
     * @return array{id: int, title: string, label: string, excerpt: string, body: string, format: string, bodyHtml: string|null, visibility: string, commentCount: int, hasImages: bool, thumbnails: list<string>, images: list<array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}>, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}, linkCard: array{url: string, title: string, description: string|null, siteName: string|null, domain: string, layout: string, imageUrl: string|null, imageWidth: int|null, imageHeight: int|null, fitSources: list<array{url: string, box: int}>}|null, createdAt: string, canDelete: bool, reactions: list<array{emoji: string, count: int, mine: bool}>}
     */
    public static function detail(Diary $diary, ?Member $viewer, array $reactions): array
    {
        $attachments = PostAttachments::partition($diary->images);
        $images = $attachments['images']->map([self::class, 'image'])->all();

        return [
            'id' => $diary->getKey(),
            'title' => DiaryTitle::own($diary),
            'label' => DiaryTitle::label($diary),
            'excerpt' => DiaryTitle::excerpt($diary),
            'body' => $diary->body,
            // bodyHtml is the server-rendered decoration HTML for a non-plain body, null for plain (the
            // client then renders body itself via the plain path); it is the only trusted-HTML prop.
            'format' => $diary->format->value,
            'bodyHtml' => $diary->format === BodyFormat::Plain ? null : BodyRenderer::render($diary->body, $diary->format)->toHtml(),
            'visibility' => $diary->visibility->slug(),
            'commentCount' => $diary->comments_count ?? $diary->loadCount('comments')->comments_count,
            'hasImages' => $images !== [],
            // The list-row thumbnails (number-ordered) reuse the already-loaded images, keeping the
            // DiaryDetail-extends-DiarySummary TS shape; file-less rows carry an empty url and drop out.
            'thumbnails' => array_values(array_filter(array_column($images, 'thumbnailUrl'))),
            'images' => $images,
            'files' => $attachments['files']->map([AttachmentShape::class, 'of'])->all(),
            'author' => MemberRefSerializer::ref($diary->member),
            'canDelete' => $viewer !== null && PostAccess::canDelete($viewer, $diary),
            ...BodyAttachments::for($diary, $viewer),
            'createdAt' => $diary->created_at->toIso8601String(),
            'reactions' => $reactions,
        ];
    }

    /**
     * The older/newer pager needs only identity, label, and date; null-transparent so a caller can
     * forward a missing neighbour straight through. createdAt matches detail()/summary().
     *
     * @return array{id: int, label: string, createdAt: string}|null
     */
    public static function neighbor(?Diary $diary): ?array
    {
        if ($diary === null) {
            return null;
        }

        return [
            'id' => $diary->getKey(),
            'label' => DiaryTitle::label($diary),
            'createdAt' => $diary->created_at->toIso8601String(),
        ];
    }

    /**
     * All sources are FilePolicy-gated; which one a surface takes is docs/internals/images.md,
     * "The two ladders". A row whose File is gone is tolerated defensively.
     *
     * @return array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}
     */
    public static function image(DiaryImage|DiaryCommentImage $image): array
    {
        $file = $image->file;

        return [
            'id' => $image->getKey(),
            'url' => $file?->url() ?? '',
            ...ImageLadder::of($file),
        ];
    }

    /**
     * `author` is null for a withdrawn member; `deletable` is the viewer-specific delete
     * permission, computed server-side so the client never re-derives authorization.
     *
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @return array{id: int, number: int, body: string, images: list<array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}>, linkCard: array{url: string, title: string, description: string|null, siteName: string|null, domain: string, layout: string, imageUrl: string|null, imageWidth: int|null, imageHeight: int|null, fitSources: list<array{url: string, box: int}>}|null, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, createdAt: string, deletable: bool, reactions: list<array{emoji: string, count: int, mine: bool}>}
     */
    public static function comment(DiaryComment $comment, ?Member $viewer, array $reactions): array
    {
        return [
            'id' => $comment->getKey(),
            'number' => $comment->number,
            'body' => $comment->body,
            ...SentSticker::of($comment),
            'images' => PostAttachments::partition($comment->images)['images']->map([self::class, 'image'])->all(),
            'files' => PostAttachments::partition($comment->images)['files']->map([AttachmentShape::class, 'of'])->all(),
            ...BodyAttachments::for($comment, $viewer),
            'author' => $comment->member ? MemberRefSerializer::ref($comment->member) : null,
            'createdAt' => $comment->created_at->toIso8601String(),
            'deletable' => PostAccess::offersDelete($viewer, $comment),
            'reactions' => $reactions,
        ];
    }

    /**
     * @param  Collection<int, DiaryComment>  $comments
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by comment id, as ReactionAggregates answers
     * @return list<array>
     */
    public static function comments(Collection $comments, ?Member $viewer, array $reactions): array
    {
        return $comments->map(fn (DiaryComment $comment): array => self::comment($comment, $viewer, $reactions[(int) $comment->getKey()] ?? []))->all();
    }

    /**
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by comment id
     * @return array{comments: list<array>, total: int, size: int, page: int, lastPage: int, ascending: bool, hasOlder: bool, hasNewer: bool, olderPage: int|null, newerPage: int|null}
     */
    public static function thread(DiaryCommentThread $thread, ?Member $viewer, array $reactions): array
    {
        return [
            'comments' => self::comments($thread->comments, $viewer, $reactions),
            'total' => $thread->total,
            'size' => $thread->size,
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
     * @param  LengthAwarePaginator<int, Diary>  $paginator
     * @param  'summary'|'commented'  $row
     * @return array{data: list<array>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function paginator(LengthAwarePaginator $paginator, string $row = 'summary'): array
    {
        return [
            'data' => array_map([self::class, $row], $paginator->items()),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
