<?php

declare(strict_types=1);

namespace App\Features\GroupTopic\Serializers;

use App\Features\Group\Serializers\McpBoardSerializer;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\BodyRenderer;
use App\Support\Feature;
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
            ...McpBoardSerializer::group($topic),
            'title' => $topic->name,
            'excerpt' => BodyRenderer::excerpt($topic->body, $topic->format),
            'commentCount' => (int) $topic->comments_count,
            'hasPoll' => McpPollSerializer::has($topic),
            ...McpBoardSerializer::author($topic->member),
            ...McpBoardSerializer::times($topic),
        ];
    }

    /**
     * @param  Collection<int, GroupTopicComment>  $comments  ascending by id, at most one page
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the topic's own
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $commentReactions  keyed by comment id
     * @return array<string, mixed>
     */
    public static function detail(GroupTopic $topic, Collection $comments, bool $hasMoreComments, ?int $after, Member $viewer, array $reactions, array $commentReactions): array
    {
        $topic->loadCount(['comments', 'pictures', 'nonPictures']);

        return [
            'topicId' => (int) $topic->getKey(),
            ...McpBoardSerializer::group($topic),
            'title' => $topic->name,
            'body' => BodyRenderer::plainText($topic->body, $topic->format),
            'poll' => McpPollSerializer::of($topic, $viewer),
            'talkMessageId' => Feature::GroupTalk->enabled() && $topic->talk_from_id !== null ? (int) $topic->talk_from_id : null,
            'commentCount' => (int) $topic->comments_count,
            'imageCount' => (int) $topic->pictures_count,
            'fileCount' => (int) $topic->non_pictures_count,
            ...McpBoardSerializer::author($topic->member),
            ...McpBoardSerializer::times($topic),
            'reactions' => McpReactionSerializer::chips($reactions),
            'comments' => $comments->map(fn (GroupTopicComment $comment): array => McpBoardSerializer::comment($comment, $viewer, $commentReactions[$comment->getKey()] ?? []))->values()->all(),
            'hasMoreComments' => $hasMoreComments,
            // Unchanged when nothing came back, so the caller can hand it straight back.
            'lastTopicCommentId' => $comments->isEmpty() ? $after : (int) $comments->last()->getKey(),
        ];
    }

    /**
     * @param  array{rows: Collection<int, GroupTopicComment>, hasMore: bool}  $page  rows loaded with `topic.group`
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by comment id
     * @return array{comments: list<array<string, mixed>>, hasMore: bool, lastTopicCommentId: int|null}
     */
    public static function commentFeed(array $page, ?int $after, Member $viewer, array $reactions): array
    {
        return [
            'comments' => $page['rows']->map(fn (GroupTopicComment $comment) => [
                ...McpBoardSerializer::comment($comment, $viewer, $reactions[$comment->getKey()] ?? []),
                'topicId' => (int) $comment->group_topic_id,
                'topicTitle' => $comment->topic->name,
                ...McpBoardSerializer::group($comment->topic),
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
                ...McpBoardSerializer::groupSchema($schema),
                'title' => $schema->string()->required(),
                'excerpt' => $schema->string()->required(),
                'commentCount' => $schema->integer()->required(),
                'hasPoll' => $schema->boolean()->required()->description('Whether a poll goes with it, which read-topic shows.'),
                ...McpBoardSerializer::authorSchema($schema),
                ...McpBoardSerializer::timesSchema($schema),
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
            ...McpBoardSerializer::groupSchema($schema),
            'title' => $schema->string()->required(),
            'body' => $schema->string()->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'talkMessageId' => $schema->integer()->nullable()->required()->description('The first message of the group\'s talk it was made from; null where it was not.'),
            'commentCount' => $schema->integer()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            ...McpBoardSerializer::authorSchema($schema),
            ...McpBoardSerializer::timesSchema($schema),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
            'comments' => $schema->array()->items($schema->object(McpBoardSerializer::commentProperties($schema)))->required(),
            'hasMoreComments' => $schema->boolean()->required(),
            'lastTopicCommentId' => $schema->integer()->nullable()->required(),
        ]);
    }

    /** @return array<string, Type> */
    public static function commentFeedSchema(JsonSchema $schema): array
    {
        return [
            'comments' => $schema->array()->items($schema->object([
                ...McpBoardSerializer::commentProperties($schema),
                'topicId' => $schema->integer()->required(),
                'topicTitle' => $schema->string()->required(),
                ...McpBoardSerializer::groupSchema($schema),
            ]))->required(),
            'hasMore' => $schema->boolean()->required(),
            'lastTopicCommentId' => $schema->integer()->nullable()->required(),
        ];
    }
}
