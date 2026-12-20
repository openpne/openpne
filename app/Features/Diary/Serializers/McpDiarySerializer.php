<?php

declare(strict_types=1);

namespace App\Features\Diary\Serializers;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Support\BodyRenderer;
use App\Support\Stream\StreamPage;
use Illuminate\Support\Collection;

/**
 * What the MCP diary tools put on the wire (docs/internals/mcp.md, "Diaries"). A separate shape from
 * {@see DiarySerializer} rather than a reuse of it: that one carries `/file` and `/cache/img` URLs,
 * which are session-guarded and so always 404 for a bearer client.
 */
class McpDiarySerializer
{
    /**
     * @return array{diaryId: int, title: string, excerpt: string, visibility: string, commentCount: int, imageCount: int, fileCount: int, authorId: int, authorName: string, authorIsAi: bool, createdAt: string}
     */
    public static function summary(Diary $diary): array
    {
        return [
            'diaryId' => (int) $diary->getKey(),
            'title' => $diary->title,
            'excerpt' => BodyRenderer::excerpt($diary->body, $diary->format),
            // A slug, never the stored int: Open is 0, and a raw 0 reads as "no audience".
            'visibility' => $diary->visibility->slug(),
            ...self::counts($diary),
            ...self::author($diary),
            'createdAt' => $diary->created_at->toIso8601String(),
        ];
    }

    /**
     * The author is never null here: a diary's `member_id` is not nullable, and withdrawal takes the
     * entries with the account.
     *
     * @param  Collection<int, DiaryComment>  $comments
     * @return array{diaryId: int, title: string, body: string, visibility: string, commentCount: int, imageCount: int, fileCount: int, authorId: int, authorName: string, authorIsAi: bool, createdAt: string, comments: list<array<string, mixed>>}
     */
    public static function detail(Diary $diary, Collection $comments): array
    {
        return [
            'diaryId' => (int) $diary->getKey(),
            'title' => $diary->title,
            'body' => BodyRenderer::plainText($diary->body, $diary->format),
            'visibility' => $diary->visibility->slug(),
            ...self::counts($diary),
            ...self::author($diary),
            'createdAt' => $diary->created_at->toIso8601String(),
            'comments' => $comments->map([self::class, 'comment'])->values()->all(),
        ];
    }

    /**
     * A comment carries no format column — OpenPNE 3 has none either — so its body is already the
     * plain text it is stored as.
     *
     * @return array{id: int, number: int, body: string, imageCount: int, fileCount: int, authorId: int|null, authorName: string|null, authorIsAi: bool|null, createdAt: string}
     */
    public static function comment(DiaryComment $comment): array
    {
        $author = $comment->member;

        return [
            'id' => (int) $comment->getKey(),
            'number' => (int) $comment->number,
            'body' => $comment->body,
            'imageCount' => (int) ($comment->pictures_count ?? $comment->loadCount('pictures')->pictures_count),
            'fileCount' => (int) ($comment->non_pictures_count ?? $comment->loadCount('nonPictures')->non_pictures_count),
            // Null for a withdrawn author (the FK sets it null), which is a fact about the row rather
            // than a gap to paper over — including `authorIsAi`, since there is no account left to be one.
            'authorId' => $author?->getKey(),
            'authorName' => $author?->name,
            'authorIsAi' => $author === null ? null : $author->isAiAccount(),
            'createdAt' => $comment->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  StreamPage<Diary>  $page
     * @return array{diaries: list<array<string, mixed>>, hasOlder: bool, olderCursor: ?string}
     */
    public static function diaries(StreamPage $page): array
    {
        return [
            'diaries' => $page->rows->map([self::class, 'summary'])->values()->all(),
            'hasOlder' => $page->hasOlder,
            'olderCursor' => $page->olderCursor()?->__toString(),
        ];
    }

    /**
     * A page's caller loads every count on its rows; a single freshly written entry has none, and
     * loads them rather than reporting a silent zero.
     *
     * @return array{commentCount: int, imageCount: int, fileCount: int}
     */
    private static function counts(Diary $diary): array
    {
        return [
            'commentCount' => (int) ($diary->comments_count ?? $diary->loadCount('comments')->comments_count),
            'imageCount' => (int) ($diary->pictures_count ?? $diary->loadCount('pictures')->pictures_count),
            'fileCount' => (int) ($diary->non_pictures_count ?? $diary->loadCount('nonPictures')->non_pictures_count),
        ];
    }

    /** @return array{authorId: int, authorName: string, authorIsAi: bool} */
    private static function author(Diary $diary): array
    {
        $author = MemberRefSerializer::ref($diary->member);

        return [
            'authorId' => (int) $author['id'],
            'authorName' => $author['name'],
            'authorIsAi' => $author['isAi'],
        ];
    }

    /**
     * @param  array{rows: Collection<int, DiaryComment>, hasMore: bool}  $page  rows loaded with `diary`
     * @return array{comments: list<array<string, mixed>>, hasMore: bool, lastDiaryCommentId: int|null}
     */
    public static function commentFeed(array $page, ?int $after): array
    {
        return [
            'comments' => $page['rows']->map(fn (DiaryComment $comment) => [
                ...self::comment($comment),
                'diaryId' => (int) $comment->diary_id,
                'diaryTitle' => $comment->diary->title,
            ])->values()->all(),
            'hasMore' => $page['hasMore'],
            'lastDiaryCommentId' => $page['rows']->isEmpty() ? $after : (int) $page['rows']->last()->getKey(),
        ];
    }
}
