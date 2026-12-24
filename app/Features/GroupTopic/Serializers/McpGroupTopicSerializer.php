<?php

declare(strict_types=1);

namespace App\Features\GroupTopic\Serializers;

use App\Features\Polls\Serializers\McpPollSerializer;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\BodyRenderer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;

class McpGroupTopicSerializer
{
    /** The highest page list-topics serves; a deeper OFFSET is refused rather than scanned. */
    public const MAX_PAGE = 1000;

    /**
     * Callers load `group`, `member` and `comments_count` on every row.
     *
     * @param  LengthAwarePaginator<int, GroupTopic>  $page
     * @return array{topics: list<array<string, mixed>>, page: int, hasMore: bool, afterTopicId: int|null, hasNewer: bool}
     */
    public static function topics(LengthAwarePaginator $page, ?int $start): array
    {
        return [
            'topics' => $page->getCollection()->map([self::class, 'summary'])->values()->all(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages() && $page->currentPage() < self::MAX_PAGE,
            'afterTopicId' => $start,
            'hasNewer' => false,
        ];
    }

    /**
     * `page` and `hasMore` keep their types for a client holding the schema from before the position.
     *
     * @param  array{rows: Collection<int, GroupTopic>, hasMore: bool}  $page  rows loaded as for topics()
     * @return array{topics: list<array<string, mixed>>, page: int, hasMore: bool, afterTopicId: int, hasNewer: bool}
     */
    public static function topicsAfter(array $page, int $after): array
    {
        return [
            'topics' => $page['rows']->map([self::class, 'summary'])->values()->all(),
            'page' => 1,
            'hasMore' => false,
            'afterTopicId' => $page['rows']->isEmpty() ? $after : (int) $page['rows']->last()->getKey(),
            'hasNewer' => $page['hasMore'],
        ];
    }

    /** @return array<string, mixed> */
    public static function summary(GroupTopic $topic): array
    {
        return [
            'topicId' => (int) $topic->getKey(),
            ...self::group($topic),
            'title' => $topic->name,
            'excerpt' => BodyRenderer::excerpt($topic->body, $topic->format),
            'commentCount' => (int) $topic->comments_count,
            'hasPoll' => McpPollSerializer::has($topic),
            ...self::author($topic->member),
            ...self::times($topic),
        ];
    }

    /**
     * @param  Collection<int, GroupTopicComment>  $comments  ascending by id, at most one page
     * @return array<string, mixed>
     */
    public static function detail(GroupTopic $topic, Collection $comments, bool $hasMoreComments, ?int $after, Member $viewer): array
    {
        $topic->loadCount(['comments', 'pictures', 'nonPictures']);

        return [
            'topicId' => (int) $topic->getKey(),
            ...self::group($topic),
            'title' => $topic->name,
            'body' => BodyRenderer::plainText($topic->body, $topic->format),
            'poll' => McpPollSerializer::of($topic, $viewer),
            'commentCount' => (int) $topic->comments_count,
            'imageCount' => (int) $topic->pictures_count,
            'fileCount' => (int) $topic->non_pictures_count,
            ...self::author($topic->member),
            ...self::times($topic),
            'comments' => $comments->map(fn (GroupTopicComment $comment): array => self::comment($comment, $viewer))->values()->all(),
            'hasMoreComments' => $hasMoreComments,
            // Unchanged when nothing came back, so the caller can hand it straight back.
            'lastTopicCommentId' => $comments->isEmpty() ? $after : (int) $comments->last()->getKey(),
        ];
    }

    /** @return array{id: int, number: int, body: string, poll: array<string, mixed>|null, imageCount: int, fileCount: int, authorId: int|null, authorName: string|null, authorIsAi: bool|null, createdAt: string} */
    public static function comment(GroupTopicComment $comment, Member $viewer): array
    {
        return [
            'id' => (int) $comment->getKey(),
            'number' => (int) $comment->number,
            'body' => $comment->body,
            'poll' => McpPollSerializer::of($comment, $viewer),
            'imageCount' => (int) $comment->pictures_count,
            'fileCount' => (int) $comment->non_pictures_count,
            ...self::author($comment->member),
            'createdAt' => $comment->created_at->toIso8601String(),
        ];
    }

    /** @return array{groupId: int, groupName: string} */
    private static function group(GroupTopic $topic): array
    {
        return ['groupId' => (int) $topic->group_id, 'groupName' => $topic->group->name];
    }

    /**
     * All three are null for a withdrawn author: the FK sets member_id null and there is no account
     * left to be an AI one.
     *
     * @return array{authorId: int|null, authorName: string|null, authorIsAi: bool|null}
     */
    private static function author(?Member $author): array
    {
        return [
            'authorId' => $author?->getKey(),
            'authorName' => $author?->name,
            'authorIsAi' => $author?->isAiAccount(),
        ];
    }

    /** @return array{createdAt: string, bumpedAt: string, editedAt: string|null} */
    private static function times(GroupTopic $topic): array
    {
        return [
            'createdAt' => $topic->created_at->toIso8601String(),
            'bumpedAt' => $topic->bumped_at->toIso8601String(),
            'editedAt' => $topic->edited_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array{rows: Collection<int, GroupTopicComment>, hasMore: bool}  $page  rows loaded with `topic.group`
     * @return array{comments: list<array<string, mixed>>, hasMore: bool, lastTopicCommentId: int|null}
     */
    public static function commentFeed(array $page, ?int $after, Member $viewer): array
    {
        return [
            'comments' => $page['rows']->map(fn (GroupTopicComment $comment) => [
                ...self::comment($comment, $viewer),
                'topicId' => (int) $comment->group_topic_id,
                'topicTitle' => $comment->topic->name,
                ...self::group($comment->topic),
            ])->values()->all(),
            'hasMore' => $page['hasMore'],
            'lastTopicCommentId' => $page['rows']->isEmpty() ? $after : (int) $page['rows']->last()->getKey(),
        ];
    }

    /** @return array<string, Type> */
    public static function topicsSchema(JsonSchema $schema): array
    {
        return [
            'topics' => $schema->array()->items($schema->object([
                'topicId' => $schema->integer()->required(),
                ...self::groupSchema($schema),
                'title' => $schema->string()->required(),
                'excerpt' => $schema->string()->required(),
                'commentCount' => $schema->integer()->required(),
                'hasPoll' => $schema->boolean()->required()->description('Whether a poll goes with it, which read-topic shows.'),
                ...self::authorSchema($schema),
                ...self::timesSchema($schema),
            ]))->required(),
            'page' => $schema->integer()->required(),
            'hasMore' => $schema->boolean()->required(),
            'afterTopicId' => $schema->integer()->nullable()->required(),
            'hasNewer' => $schema->boolean()->required(),
        ];
    }

    public static function detailSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'topicId' => $schema->integer()->required(),
            ...self::groupSchema($schema),
            'title' => $schema->string()->required(),
            'body' => $schema->string()->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'commentCount' => $schema->integer()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            ...self::authorSchema($schema),
            ...self::timesSchema($schema),
            'comments' => $schema->array()->items($schema->object(self::commentProperties($schema)))->required(),
            'hasMoreComments' => $schema->boolean()->required(),
            'lastTopicCommentId' => $schema->integer()->nullable()->required(),
        ]);
    }

    /** @return array<string, Type> */
    public static function commentFeedSchema(JsonSchema $schema): array
    {
        return [
            'comments' => $schema->array()->items($schema->object([
                ...self::commentProperties($schema),
                'topicId' => $schema->integer()->required(),
                'topicTitle' => $schema->string()->required(),
                ...self::groupSchema($schema),
            ]))->required(),
            'hasMore' => $schema->boolean()->required(),
            'lastTopicCommentId' => $schema->integer()->nullable()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function commentProperties(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required(),
            'number' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            ...self::authorSchema($schema),
            'createdAt' => $schema->string()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function groupSchema(JsonSchema $schema): array
    {
        return [
            'groupId' => $schema->integer()->required(),
            'groupName' => $schema->string()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function authorSchema(JsonSchema $schema): array
    {
        return [
            'authorId' => $schema->integer()->nullable()->required(),
            'authorName' => $schema->string()->nullable()->required(),
            'authorIsAi' => $schema->boolean()->nullable()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function timesSchema(JsonSchema $schema): array
    {
        return [
            'createdAt' => $schema->string()->required(),
            'bumpedAt' => $schema->string()->required(),
            'editedAt' => $schema->string()->nullable()->required(),
        ];
    }
}
