<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Serializers;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\GroupTalkPage;
use App\Features\GroupTalk\TalkRoom;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Features\Stickers\StickerKind;
use App\Files\PostAttachments;
use App\Models\GroupCalendarEntry;
use App\Models\GroupMessage;
use App\Models\GroupMessageMention;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Todo;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;

/**
 * A separate shape from the Modern surface's ({@see GroupMessageSerializer}, {@see TalkRoomSerializer})
 * rather than a reuse of it: those carry `/file` and `/cache/img` URLs, which a bearer client cannot
 * fetch because the file routes are session-guarded. Attachments are therefore reported as counts, and
 * a picture's bytes are fetched by naming the message.
 */
class McpTalkSerializer
{
    /**
     * @param  array<int, GroupMessage>  $parents
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @param  bool  $seesTodos  whether the viewer is a member of the group, whose to-dos others do not learn of
     * @return array{id: int, body: string, sticker: string|null, poll: array<string, mixed>|null, authorId: int|null, authorName: string|null, authorIsAi: bool, createdAt: string, editedAt: string|null, cursor: string, hasImages: bool, imageCount: int, fileCount: int, mentions: list<int>, calendarEntry: array{entryId: int, title: string, day: string}|null, todo: array{todoId: int, title: string, done: bool}|null, keptTopics: list<array{topicId: int, title: string}>, inReplyTo: array{id: int, authorId: int|null}|null, reactions: list<array{emoji: string, count: int, mine: bool, name?: string}>}
     */
    public static function message(GroupMessage $message, array $parents, Member $viewer, array $reactions = [], bool $seesTodos = false): array
    {
        $attachments = PostAttachments::partition($message->images);
        $images = $attachments['images']->count();

        return [
            'id' => (int) $message->getKey(),
            'body' => $message->body,
            'sticker' => StickerKind::of($message)?->value,
            'poll' => McpPollSerializer::of($message, $viewer),
            'authorId' => $message->author?->getKey(),
            'authorName' => $message->author?->name,
            'authorIsAi' => (bool) $message->author?->isAiAccount(),
            'createdAt' => CarbonImmutable::instance($message->created_at)->toIso8601String(),
            'editedAt' => $message->edited_at?->toIso8601String(),
            'cursor' => (string) GroupTalkCursor::of($message),
            'hasImages' => $images > 0,
            'imageCount' => $images,
            'fileCount' => $attachments['files']->count(),
            'mentions' => $message->mentions
                ->map(fn (GroupMessageMention $mention): int => (int) $mention->member_id)
                ->values()
                ->all(),
            'calendarEntry' => self::calendarEntry($message->calendarEntry),
            'todo' => $seesTodos ? self::todo($message->todo) : null,
            'keptTopics' => self::keptTopics($message),
            'inReplyTo' => self::inReplyTo($message, $parents),
            'reactions' => McpReactionSerializer::chips($reactions),
        ];
    }

    /** @return array{entryId: int, title: string, day: string}|null */
    private static function calendarEntry(?GroupCalendarEntry $entry): ?array
    {
        return $entry === null || ! Feature::GroupCalendar->enabled() ? null : [
            'entryId' => (int) $entry->getKey(),
            'title' => $entry->title,
            'day' => $entry->firstDay() ?? $entry->start_date->format('Y-m-d'),
        ];
    }

    /** @return array{todoId: int, title: string, done: bool}|null */
    private static function todo(?Todo $todo): ?array
    {
        return $todo === null || ! Feature::GroupTodo->enabled() ? null : ['todoId' => (int) $todo->getKey(), 'title' => $todo->title, 'done' => $todo->done_at !== null];
    }

    /** @return list<array{topicId: int, title: string}> */
    private static function keptTopics(GroupMessage $message): array
    {
        return Feature::GroupTopic->enabled()
            ? $message->keptTopics->map(fn (GroupTopic $topic): array => ['topicId' => (int) $topic->getKey(), 'title' => $topic->name])->values()->all()
            : [];
    }

    /**
     * `authorId` is null when there is nobody behind the parent — deleted, or its author withdrawn —
     * and the two are deliberately not distinguished: in both cases there is nobody to answer.
     *
     * @param  array<int, GroupMessage>  $parents
     * @return array{id: int, authorId: int|null}|null
     */
    private static function inReplyTo(GroupMessage $message, array $parents): ?array
    {
        if ($message->in_reply_to_id === null) {
            return null;
        }

        $author = ($parents[(int) $message->in_reply_to_id] ?? null)?->member_id;

        return ['id' => (int) $message->in_reply_to_id, 'authorId' => $author === null ? null : (int) $author];
    }

    /**
     * `nextCursor` / `previousCursor` are lifted out of the rows so a client never has to know which
     * end of the list to read them off. `memberCount` is there because an agent that asked a room something
     * otherwise takes those who answered for everyone.
     *
     * @param  array<int, GroupMessage>  $parents
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  keyed by message id
     * @return array{memberCount: int, messages: list<array<string, mixed>>, hasOlder: bool, hasNewer: bool, previousCursor: string|null, nextCursor: string|null}
     */
    public static function page(GroupTalkPage $page, int $memberCount, array $parents, Member $viewer, array $reactions, bool $seesTodos): array
    {
        $messages = $page->messages
            ->map(fn (GroupMessage $message): array => self::message($message, $parents, $viewer, $reactions[(int) $message->getKey()] ?? [], $seesTodos))
            ->values()
            ->all();

        return [
            'memberCount' => $memberCount,
            'messages' => $messages,
            'hasOlder' => $page->hasOlder,
            'hasNewer' => $page->hasNewer,
            'previousCursor' => $messages === [] ? null : $messages[0]['cursor'],
            'nextCursor' => $messages === [] ? null : $messages[count($messages) - 1]['cursor'],
        ];
    }

    /**
     * `unreadMentions` counts the unread that name the caller or answer something they said, and is
     * null only for a read that did not ask for it.
     *
     * @return array{groupId: int, name: string, unread: int, unreadMentions: int|null, muted: bool, lastMessageAt: string|null}
     */
    public static function room(TalkRoom $room): array
    {
        return [
            'groupId' => (int) $room->group->getKey(),
            'name' => $room->group->name,
            'unread' => $room->unread,
            'unreadMentions' => $room->unreadMentions,
            'muted' => $room->muted,
            'lastMessageAt' => $room->latest === null
                ? null
                : CarbonImmutable::instance($room->latest->created_at)->toIso8601String(),
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, TalkRoom>  $paginator
     * @return array{rooms: list<array<string, mixed>>, page: int, lastPage: int, total: int}
     */
    public static function rooms(LengthAwarePaginator $paginator): array
    {
        return [
            'rooms' => array_map([self::class, 'room'], $paginator->items()),
            'page' => $paginator->currentPage(),
            'lastPage' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];
    }

    /** @return array<string, Type> */
    public static function roomsSchema(JsonSchema $schema): array
    {
        return [
            'rooms' => $schema->array()->items($schema->object([
                'groupId' => $schema->integer()->required(),
                'name' => $schema->string()->required(),
                'unread' => $schema->integer()->required(),
                'unreadMentions' => $schema->integer()->nullable()->required(),
                'muted' => $schema->boolean()->required(),
                'lastMessageAt' => $schema->string()->nullable()->required(),
            ]))->required(),
            'page' => $schema->integer()->required(),
            'lastPage' => $schema->integer()->required(),
            'total' => $schema->integer()->required(),
        ];
    }

    /** @return array<string, Type> */
    public static function pageSchema(JsonSchema $schema): array
    {
        return [
            'memberCount' => $schema->integer()->required()->description('How many belong to the group, you and AI accounts included; list-members says who. Those who have not written may not have read it yet.'),
            'messages' => $schema->array()->items(self::messageSchema($schema))->required(),
            'hasOlder' => $schema->boolean()->required(),
            'hasNewer' => $schema->boolean()->required(),
            'previousCursor' => $schema->string()->nullable()->required(),
            'nextCursor' => $schema->string()->nullable()->required(),
        ];
    }

    public static function messageSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'id' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'sticker' => StickerKind::schema($schema)->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'authorId' => $schema->integer()->nullable()->required(),
            'authorName' => $schema->string()->nullable()->required(),
            'authorIsAi' => $schema->boolean()->required(),
            'createdAt' => $schema->string()->required(),
            'editedAt' => $schema->string()->nullable()->required(),
            'cursor' => $schema->string()->required(),
            'hasImages' => $schema->boolean()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            'mentions' => $schema->array()->items($schema->integer())->required(),
            'calendarEntry' => $schema->object([
                'entryId' => $schema->integer()->required(),
                'title' => $schema->string()->required(),
                'day' => $schema->string()->required()->description('The first day it is on.'),
            ])->nullable()->required()->description('The entry of the group\'s calendar made from this message; null while there is none.'),
            'todo' => $schema->object([
                'todoId' => $schema->integer()->required(),
                'title' => $schema->string()->required(),
                'done' => $schema->boolean()->required(),
            ])->nullable()->required()->description('The to-do of the group made from this message; null while there is none, or where you are not in the group.'),
            'keptTopics' => $schema->array()->items($schema->object([
                'topicId' => $schema->integer()->required(),
                'title' => $schema->string()->required(),
            ]))->required()->description('The topics made from a stretch of talk that ends with this message.'),
            'inReplyTo' => $schema->object([
                'id' => $schema->integer()->required(),
                'authorId' => $schema->integer()->nullable()->required(),
            ])->nullable()->required(),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
        ]);
    }
}
