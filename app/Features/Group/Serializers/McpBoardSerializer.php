<?php

declare(strict_types=1);

namespace App\Features\Group\Serializers;

use App\Features\Polls\Serializers\McpPollSerializer;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Features\Stickers\StickerKind;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** What the MCP tools say alike of the two kinds of post on a board, a topic and an event. */
final class McpBoardSerializer
{
    /**
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @return array{id: int, number: int, body: string, sticker: string|null, poll: array<string, mixed>|null, imageCount: int, fileCount: int, authorId: int|null, authorName: string|null, authorIsAi: bool|null, createdAt: string, reactions: list<array<string, mixed>>}
     */
    public static function comment(GroupTopicComment|GroupEventComment $comment, Member $viewer, array $reactions): array
    {
        return [
            'id' => (int) $comment->getKey(),
            'number' => (int) $comment->number,
            'body' => $comment->body,
            'sticker' => StickerKind::of($comment)?->value,
            'poll' => McpPollSerializer::of($comment, $viewer),
            'imageCount' => (int) $comment->pictures_count,
            'fileCount' => (int) $comment->non_pictures_count,
            ...self::author($comment->member),
            ...($comment instanceof GroupTopicComment ? ['authorName' => $comment->speakerName()] : []),
            'createdAt' => $comment->created_at->toIso8601String(),
            'reactions' => McpReactionSerializer::chips($reactions),
        ];
    }

    /** @return array{groupId: int, groupName: string} */
    public static function group(GroupTopic|GroupEvent $post): array
    {
        return ['groupId' => (int) $post->group_id, 'groupName' => $post->group->name];
    }

    /**
     * All three are null for a withdrawn author: the FK sets member_id null and there is no account
     * left to be an AI one. A topic and its comments give the name of an imported author in its place.
     *
     * @return array{authorId: int|null, authorName: string|null, authorIsAi: bool|null}
     */
    public static function author(?Member $author): array
    {
        return [
            'authorId' => $author?->getKey(),
            'authorName' => $author?->name,
            'authorIsAi' => $author?->isAiAccount(),
        ];
    }

    /** @return array{createdAt: string, bumpedAt: string, editedAt: string|null} */
    public static function times(GroupTopic|GroupEvent $post): array
    {
        return [
            'createdAt' => $post->created_at->toIso8601String(),
            'bumpedAt' => $post->bumped_at->toIso8601String(),
            'editedAt' => $post->edited_at?->toIso8601String(),
        ];
    }

    /** @return array<string, Type> */
    public static function commentProperties(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required(),
            'number' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'sticker' => StickerKind::schema($schema)->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            ...self::authorSchema($schema),
            'createdAt' => $schema->string()->required(),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
        ];
    }

    /** @return array<string, Type> */
    public static function groupSchema(JsonSchema $schema): array
    {
        return [
            'groupId' => $schema->integer()->required(),
            'groupName' => $schema->string()->required(),
        ];
    }

    /** @return array<string, Type> */
    public static function authorSchema(JsonSchema $schema): array
    {
        return [
            'authorId' => $schema->integer()->nullable()->required(),
            'authorName' => $schema->string()->nullable()->required(),
            'authorIsAi' => $schema->boolean()->nullable()->required(),
        ];
    }

    /** @return array<string, Type> */
    public static function timesSchema(JsonSchema $schema): array
    {
        return [
            'createdAt' => $schema->string()->required(),
            'bumpedAt' => $schema->string()->required(),
            'editedAt' => $schema->string()->nullable()->required(),
        ];
    }
}
