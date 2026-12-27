<?php

declare(strict_types=1);

namespace App\Features\Timeline\Serializers;

use App\Features\Polls\Serializers\McpPollSerializer;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Features\Stickers\StickerKind;
use App\Files\PostAttachments;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\TimelinePostMention;
use App\Support\Stream\StreamPage;
use App\Support\Visibility;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;

/** What the MCP timeline tools put on the wire (docs/internals/mcp.md, "Timeline"). */
class McpTimelineSerializer
{
    /**
     * @param  StreamPage<TimelinePost>  $page
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by post id
     * @return array{posts: list<array<string, mixed>>, hasOlder: bool, olderCursor: string|null, afterTimelinePostId: int|null, hasNewer: bool}
     */
    public static function posts(StreamPage $page, ?int $start, Member $viewer, array $reactions): array
    {
        return [
            'posts' => self::rows($page->rows, $viewer, $reactions),
            'hasOlder' => $page->hasOlder,
            'olderCursor' => $page->olderCursor()?->__toString(),
            'afterTimelinePostId' => $start,
            'hasNewer' => false,
        ];
    }

    /**
     * @param  array{rows: Collection<int, TimelinePost>, hasMore: bool}  $page
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by post id
     * @return array{posts: list<array<string, mixed>>, hasOlder: bool, olderCursor: string|null, afterTimelinePostId: int, hasNewer: bool}
     */
    public static function postsAfter(array $page, int $after, Member $viewer, array $reactions): array
    {
        return [
            'posts' => self::rows($page['rows'], $viewer, $reactions),
            'hasOlder' => false,
            'olderCursor' => null,
            'afterTimelinePostId' => $page['rows']->isEmpty() ? $after : (int) $page['rows']->last()->getKey(),
            'hasNewer' => $page['hasMore'],
        ];
    }

    /**
     * @param  array{rows: Collection<int, TimelinePost>, hasMore: bool, position: int}  $replies
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by the id of the post or the reply
     * @return array<string, mixed>
     */
    public static function thread(TimelinePost $post, array $replies, Member $viewer, array $reactions): array
    {
        return [
            ...self::post($post, $viewer, $reactions[$post->getKey()] ?? []),
            'replies' => $replies['rows']->map(fn (TimelinePost $reply): array => self::entry($reply, $viewer, $reactions[$reply->getKey()] ?? []))->values()->all(),
            'hasMoreReplies' => $replies['hasMore'],
            'lastReplyId' => $replies['position'],
        ];
    }

    /**
     * @param  Collection<int, TimelinePost>  $posts
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions
     * @return list<array<string, mixed>>
     */
    private static function rows(Collection $posts, Member $viewer, array $reactions): array
    {
        return $posts->map(fn (TimelinePost $post): array => self::post($post, $viewer, $reactions[$post->getKey()] ?? []))->values()->all();
    }

    /**
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @return array<string, mixed>
     */
    private static function post(TimelinePost $post, Member $viewer, array $reactions): array
    {
        return [
            ...self::entry($post, $viewer, $reactions),
            'visibility' => $post->audience()->slug(),
            'replyCount' => (int) $post->replies_count,
        ];
    }

    /**
     * A post or a reply, whose author is never null: withdrawal takes both with the account.
     *
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @return array<string, mixed>
     */
    private static function entry(TimelinePost $post, Member $viewer, array $reactions): array
    {
        $attachments = PostAttachments::partition($post->images);

        return [
            'timelinePostId' => (int) $post->getKey(),
            'body' => $post->body,
            'sticker' => StickerKind::of($post)?->value,
            'poll' => McpPollSerializer::of($post, $viewer),
            'imageCount' => $attachments['images']->count(),
            'fileCount' => $attachments['files']->count(),
            'mentions' => $post->mentions->map(fn (TimelinePostMention $mention): int => (int) $mention->member_id)->values()->all(),
            'authorId' => (int) $post->member->getKey(),
            'authorName' => $post->member->name,
            'authorIsAi' => $post->member->isAiAccount(),
            'createdAt' => $post->created_at->toIso8601String(),
            'editedAt' => $post->edited_at?->toIso8601String(),
            'reactions' => McpReactionSerializer::chips($reactions),
        ];
    }

    /** @return array<string, Type> */
    public static function postsSchema(JsonSchema $schema): array
    {
        return [
            'posts' => $schema->array()->items($schema->object(self::postProperties($schema)))->required(),
            'hasOlder' => $schema->boolean()->required(),
            'olderCursor' => $schema->string()->nullable()->required(),
            'afterTimelinePostId' => $schema->integer()->nullable()->required(),
            'hasNewer' => $schema->boolean()->required(),
        ];
    }

    public static function threadSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            ...self::postProperties($schema),
            'replies' => $schema->array()->items($schema->object(self::entryProperties($schema)))->required(),
            'hasMoreReplies' => $schema->boolean()->required(),
            'lastReplyId' => $schema->integer()->required()->description('Where to read on from. Lower than the last reply here while one before it may still be being saved, and 0 before any.'),
        ]);
    }

    /** @return array<string, Type> */
    private static function postProperties(JsonSchema $schema): array
    {
        return [
            ...self::entryProperties($schema),
            'visibility' => $schema->string()->enum(array_map(fn (Visibility $tier): string => $tier->slug(), [Visibility::Members, Visibility::Friends, Visibility::Private]))->required(),
            'replyCount' => $schema->integer()->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function entryProperties(JsonSchema $schema): array
    {
        return [
            'timelinePostId' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'sticker' => StickerKind::schema($schema)->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            'mentions' => $schema->array()->items($schema->integer())->required()->description('The ids of the members it names.'),
            'authorId' => $schema->integer()->required(),
            'authorName' => $schema->string()->required(),
            'authorIsAi' => $schema->boolean()->required(),
            'createdAt' => $schema->string()->required(),
            'editedAt' => $schema->string()->nullable()->required(),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
        ];
    }
}
