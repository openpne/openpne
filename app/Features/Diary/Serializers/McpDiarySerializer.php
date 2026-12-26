<?php

declare(strict_types=1);

namespace App\Features\Diary\Serializers;

use App\Features\Diary\DiaryTitle;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Features\Stickers\StickerKind;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Support\BodyRenderer;
use App\Support\BodyText;
use App\Support\Stream\StreamPage;
use App\Support\Visibility;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;

/**
 * What the MCP diary tools put on the wire (docs/internals/mcp.md, "Diaries"). A separate shape from
 * {@see DiarySerializer} rather than a reuse of it: that one carries `/file` and `/cache/img` URLs,
 * which are session-guarded and so always 404 for a bearer client.
 */
class McpDiarySerializer
{
    /**
     * @return array{diaryId: int, title: string, excerpt: string, excerptIsWhole: bool, visibility: string, commentCount: int, imageCount: int, fileCount: int, hasPoll: bool, authorId: int, authorName: string, authorIsAi: bool, createdAt: string}
     */
    public static function summary(Diary $diary): array
    {
        return [
            'diaryId' => (int) $diary->getKey(),
            'title' => DiaryTitle::own($diary),
            'excerpt' => $excerpt = BodyRenderer::excerpt($diary->body, $diary->format),
            // Cut without a mark; a little more room shows more where there is more.
            // A long text is excerpted from its beginning alone, which may be all links.
            'excerptIsWhole' => strlen((string) $diary->body) < 2000 && $excerpt === BodyRenderer::excerpt($diary->body, $diary->format, BodyText::EXCERPT_WIDTH + 10),
            // A slug, never the stored int: Open is 0, and a raw 0 reads as "no audience".
            'visibility' => $diary->visibility->slug(),
            ...self::counts($diary),
            'hasPoll' => McpPollSerializer::has($diary),
            ...self::author($diary),
            'createdAt' => $diary->created_at->toIso8601String(),
        ];
    }

    /**
     * The author is never null here: a diary's `member_id` is not nullable, and withdrawal takes the
     * entries with the account.
     *
     * @param  Collection<int, DiaryComment>  $comments
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the entry's own
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $commentReactions  keyed by comment id
     * @return array{diaryId: int, title: string, body: string, poll: array<string, mixed>|null, visibility: string, commentCount: int, imageCount: int, fileCount: int, authorId: int, authorName: string, authorIsAi: bool, createdAt: string, reactions: list<array<string, mixed>>, comments: list<array<string, mixed>>}
     */
    public static function detail(Diary $diary, Collection $comments, Member $viewer, array $reactions, array $commentReactions): array
    {
        return [
            'diaryId' => (int) $diary->getKey(),
            'title' => DiaryTitle::own($diary),
            'body' => BodyRenderer::plainText($diary->body, $diary->format),
            'poll' => McpPollSerializer::of($diary, $viewer),
            'visibility' => $diary->visibility->slug(),
            ...self::counts($diary),
            ...self::author($diary),
            'createdAt' => $diary->created_at->toIso8601String(),
            'reactions' => McpReactionSerializer::chips($reactions),
            'comments' => $comments->map(fn (DiaryComment $comment): array => self::comment($comment, $viewer, $commentReactions[$comment->getKey()] ?? []))->values()->all(),
        ];
    }

    /**
     * A comment carries no format column — OpenPNE 3 has none either — so its body is already the
     * plain text it is stored as.
     *
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @return array{id: int, number: int, body: string, sticker: string|null, poll: array<string, mixed>|null, imageCount: int, fileCount: int, authorId: int|null, authorName: string|null, authorIsAi: bool|null, createdAt: string, reactions: list<array<string, mixed>>}
     */
    public static function comment(DiaryComment $comment, Member $viewer, array $reactions): array
    {
        $author = $comment->member;

        return [
            'id' => (int) $comment->getKey(),
            'number' => (int) $comment->number,
            'body' => $comment->body,
            'sticker' => StickerKind::of($comment)?->value,
            'poll' => McpPollSerializer::of($comment, $viewer),
            'imageCount' => (int) ($comment->pictures_count ?? $comment->loadCount('pictures')->pictures_count),
            'fileCount' => (int) ($comment->non_pictures_count ?? $comment->loadCount('nonPictures')->non_pictures_count),
            // Null for a withdrawn author (the FK sets it null), which is a fact about the row rather
            // than a gap to paper over — including `authorIsAi`, since there is no account left to be one.
            'authorId' => $author?->getKey(),
            'authorName' => $author?->name,
            'authorIsAi' => $author === null ? null : $author->isAiAccount(),
            'createdAt' => $comment->created_at->toIso8601String(),
            'reactions' => McpReactionSerializer::chips($reactions),
        ];
    }

    /**
     * @param  StreamPage<Diary>  $page
     * @return array{diaries: list<array<string, mixed>>, hasOlder: bool, olderCursor: ?string, afterDiaryId: int|null, hasNewer: bool}
     */
    public static function diaries(StreamPage $page, ?int $start): array
    {
        return [
            'diaries' => $page->rows->map([self::class, 'summary'])->values()->all(),
            'hasOlder' => $page->hasOlder,
            'olderCursor' => $page->olderCursor()?->__toString(),
            'afterDiaryId' => $start,
            'hasNewer' => false,
        ];
    }

    /**
     * @param  array{rows: Collection<int, Diary>, hasMore: bool}  $page
     * @return array{diaries: list<array<string, mixed>>, hasOlder: bool, olderCursor: ?string, afterDiaryId: int, hasNewer: bool}
     */
    public static function diariesAfter(array $page, int $after): array
    {
        return [
            'diaries' => $page['rows']->map([self::class, 'summary'])->values()->all(),
            'hasOlder' => false,
            'olderCursor' => null,
            'afterDiaryId' => $page['rows']->isEmpty() ? $after : (int) $page['rows']->last()->getKey(),
            'hasNewer' => $page['hasMore'],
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
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by comment id
     * @return array{comments: list<array<string, mixed>>, hasMore: bool, lastDiaryCommentId: int|null}
     */
    public static function commentFeed(array $page, ?int $after, Member $viewer, array $reactions): array
    {
        return [
            'comments' => $page['rows']->map(fn (DiaryComment $comment) => [
                ...self::comment($comment, $viewer, $reactions[$comment->getKey()] ?? []),
                'diaryId' => (int) $comment->diary_id,
                'diaryTitle' => DiaryTitle::label($comment->diary),
            ])->values()->all(),
            'hasMore' => $page['hasMore'],
            'lastDiaryCommentId' => $page['rows']->isEmpty() ? $after : (int) $page['rows']->last()->getKey(),
        ];
    }

    /** @return array<string, Type> */
    public static function diariesSchema(JsonSchema $schema): array
    {
        return [
            'diaries' => $schema->array()->items(self::summarySchema($schema))->required(),
            'hasOlder' => $schema->boolean()->required(),
            'olderCursor' => $schema->string()->nullable()->required(),
            'afterDiaryId' => $schema->integer()->nullable()->required(),
            'hasNewer' => $schema->boolean()->required(),
        ];
    }

    public static function summarySchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'diaryId' => $schema->integer()->required(),
            'title' => $schema->string()->required()->description('Empty when the entry was posted without one.'),
            'excerpt' => $schema->string()->required(),
            'excerptIsWhole' => $schema->boolean()->required()->description('Whether the excerpt is all of the text, so that read-diary would add only its pictures, poll and comments.'),
            'hasPoll' => $schema->boolean()->required()->description('Whether a poll goes with it, which read-diary shows.'),
            ...self::entrySchema($schema),
        ]);
    }

    public static function detailSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'diaryId' => $schema->integer()->required(),
            'title' => $schema->string()->required()->description('Empty when the entry was posted without one.'),
            'body' => $schema->string()->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            ...self::entrySchema($schema),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
            'comments' => $schema->array()->items(self::commentSchema($schema))->required(),
        ]);
    }

    public static function commentSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object(self::commentProperties($schema));
    }

    /** @return array<string, Type> */
    public static function commentFeedSchema(JsonSchema $schema): array
    {
        return [
            'comments' => $schema->array()->items($schema->object([
                ...self::commentProperties($schema),
                'diaryId' => $schema->integer()->required(),
                'diaryTitle' => $schema->string()->required()->description('The entry\'s title, or the opening of its text when it has none.'),
            ]))->required(),
            'hasMore' => $schema->boolean()->required(),
            'lastDiaryCommentId' => $schema->integer()->nullable()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function entrySchema(JsonSchema $schema): array
    {
        return [
            'visibility' => $schema->string()->enum(array_map(fn (Visibility $tier): string => $tier->slug(), Visibility::cases()))->required(),
            'commentCount' => $schema->integer()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            'authorId' => $schema->integer()->required(),
            'authorName' => $schema->string()->required(),
            'authorIsAi' => $schema->boolean()->required(),
            'createdAt' => $schema->string()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function commentProperties(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required(),
            'number' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'sticker' => StickerKind::schema($schema)->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            'authorId' => $schema->integer()->nullable()->required(),
            'authorName' => $schema->string()->nullable()->required(),
            'authorIsAi' => $schema->boolean()->nullable()->required(),
            'createdAt' => $schema->string()->required(),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
        ];
    }
}
