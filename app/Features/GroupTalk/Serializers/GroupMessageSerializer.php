<?php

namespace App\Features\GroupTalk\Serializers;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\GroupTalkPage;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\SavedMessages;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Stickers\SentSticker;
use App\Files\AttachmentShape;
use App\Files\FileOwners;
use App\Files\ImageLadder;
use App\Files\PostAttachments;
use App\LinkCard\BodyAttachments;
use App\Models\GroupCalendarEntry;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\GroupMessageMention;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Todo;
use App\Support\ChatPreview;
use App\Support\Feature;
use App\Support\SearchExcerpt;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Every message carries its own `cursor`, so the tuple encoding stays on this side and a client never
 * assembles one out of a timestamp and an id.
 */
class GroupMessageSerializer
{
    /**
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the message's chip row,
     *                                                                         passed in rather than read off the model, which no page hydrates
     * @param  array<int, GroupMessage>  $parents  the answered messages of the whole page; required
     *                                             rather than defaulted, since a caller that omitted it would draw every
     *                                             reply as one whose parent was deleted
     * @return array{id: int, body: string, sticker: string|null, stickerPicture: array{fitSources: list<array{url: string, box: int}>, animatedSources: list<array{url: string, box: int}>, width: int|null, height: int|null}|null, createdAt: string, editedAt: string|null, cursor: string, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, mentions: list<array{memberId: int, offset: int, length: int}>, images: list<array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}>, linkCard: array{url: string, title: string, description: string|null, siteName: string|null, domain: string, layout: string, imageUrl: string|null, imageWidth: int|null, imageHeight: int|null, fitSources: list<array{url: string, box: int}>}|null, calendarEntry: array{title: string, day: string}|null, todo: array{id: int, title: string, done: bool}|null, reactions: list<array{emoji: string, count: int, mine: bool}>, inReplyTo: array{deleted: bool, id?: int, cursor?: string, author?: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, excerpt?: string, thumbnailUrl?: string|null}|null, saved: bool, isOwn: bool, canEdit: bool, canDelete: bool}
     */
    public static function message(GroupMessage $message, GroupTalkPermissions $permissions, array $reactions, array $parents): array
    {
        // The rows in hand are the ones FilePolicy would otherwise read again for each picture it signs.
        self::noteOwners($message);
        self::noteOwners($parents[(int) $message->in_reply_to_id] ?? null);

        return [
            'id' => $message->getKey(),
            'body' => $message->body,
            ...SentSticker::of($message),
            'createdAt' => self::instant($message->created_at),
            'editedAt' => $message->edited_at === null ? null : self::instant($message->edited_at),
            'cursor' => (string) GroupTalkCursor::of($message),
            'author' => self::author($message->author),
            'mentions' => self::mentions($message),
            'images' => PostAttachments::partition($message->images)['images']->map([self::class, 'image'])->values()->all(),
            'files' => PostAttachments::partition($message->images)['files']->map([AttachmentShape::class, 'of'])->values()->all(),
            ...BodyAttachments::for($message, $permissions->member),
            'calendarEntry' => self::calendarEntry($message->calendarEntry),
            'todo' => $permissions->canPost ? self::todo($message->todo) : null,
            'keptTopics' => self::keptTopics($message),
            'reactions' => $reactions,
            'inReplyTo' => self::inReplyTo($message, $parents),
            'saved' => app(SavedMessages::class)->has($permissions->member, $message),
            'isOwn' => $permissions->owns($message),
            'canEdit' => $permissions->canEdit($message),
            'canDelete' => $permissions->canDelete($message),
        ];
    }

    /**
     * Named to every reader of the talk, as the board opens to the same people. A diary made from it is not: its
     * readers are the ones its author chose.
     *
     * @return list<array{id: int, name: string}>
     */
    private static function keptTopics(GroupMessage $message): array
    {
        return Feature::GroupTopic->enabled()
            ? $message->keptTopics->map(fn (GroupTopic $topic): array => ['id' => (int) $topic->getKey(), 'name' => $topic->name])->all()
            : [];
    }

    /** @return array{title: string, day: string}|null */
    private static function calendarEntry(?GroupCalendarEntry $entry): ?array
    {
        return $entry === null || ! Feature::GroupCalendar->enabled() ? null : ['title' => $entry->title, 'day' => $entry->firstDay() ?? $entry->start_date->format('Y-m-d')];
    }

    /** @return array{id: int, title: string, done: bool}|null */
    private static function todo(?Todo $todo): ?array
    {
        return $todo === null || ! Feature::GroupTodo->enabled() ? null : ['id' => (int) $todo->getKey(), 'title' => $todo->title, 'done' => $todo->done_at !== null];
    }

    /**
     * Only one level travels: a parent that is itself a reply describes its own text here, never its
     * own parent. `excerpt` is a payload bound ({@see ChatPreview}), with the visible truncation left
     * to the client's clip.
     *
     * @param  array<int, GroupMessage>  $parents
     * @return array{deleted: bool, id?: int, cursor?: string, author?: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, excerpt?: string, thumbnailUrl?: string|null}|null
     */
    private static function inReplyTo(GroupMessage $message, array $parents): ?array
    {
        if ($message->in_reply_to_id === null) {
            return null;
        }

        $parent = $parents[(int) $message->in_reply_to_id] ?? null;

        if ($parent === null) {
            return ['deleted' => true];
        }
        $parentPictures = PostAttachments::partition($parent->images)['images'];

        return [
            'deleted' => false,
            'id' => $parent->getKey(),
            'cursor' => (string) GroupTalkCursor::of($parent),
            'author' => self::author($parent->author),
            'excerpt' => ChatPreview::lineOrImages([$parent->body], $parentPictures->isNotEmpty(), $parent->images->isNotEmpty()),
            'thumbnailUrl' => $parentPictures->first()?->file?->thumbnailUrl(120, 120, square: true),
        ];
    }

    /**
     * Ascending and non-overlapping, in the relation's own offset order. No display name travels with
     * a range: the body already carries it, frozen at post time.
     *
     * @return list<array{memberId: int, offset: int, length: int}>
     */
    public static function mentions(GroupMessage $message): array
    {
        return $message->mentions
            ->map(fn (GroupMessageMention $mention): array => [
                'memberId' => (int) $mention->member_id,
                'offset' => (int) $mention->offset,
                'length' => (int) $mention->length,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $reactions  chip rows by message id;
     *                                                                                     a message nobody reacted to has no key
     * @param  array<int, GroupMessage>  $parents  the answered messages, by id
     * @return array{messages: list<array>, hasOlder: bool, hasNewer: bool}
     */
    public static function page(GroupTalkPage $page, GroupTalkPermissions $permissions, array $reactions, array $parents): array
    {
        app(SavedMessages::class)->warm($permissions->member, $page->messages->map(fn (GroupMessage $message): int => (int) $message->getKey())->all());

        return [
            'messages' => $page->messages
                ->map(fn (GroupMessage $message): array => self::message($message, $permissions, $reactions[$message->getKey()] ?? [], $parents))
                ->values()
                ->all(),
            'hasOlder' => $page->hasOlder,
            'hasNewer' => $page->hasNewer,
        ];
    }

    /**
     * @param  list<string>  $terms
     * @return array{id: int, excerpt: string, createdAt: string, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null}
     */
    public static function searchResult(GroupMessage $message, array $terms): array
    {
        return [
            'id' => $message->getKey(),
            'excerpt' => SearchExcerpt::of($message->body, $terms),
            'createdAt' => self::instant($message->created_at),
            'author' => self::author($message->author),
        ];
    }

    /** @return array{id: int, excerpt: string, createdAt: string, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null, group: array{id: int, name: string}} */
    public static function savedEntry(GroupMessage $message): array
    {
        return [
            'id' => (int) $message->getKey(),
            'excerpt' => ChatPreview::lineOrImages([$message->body], (bool) $message->pictures_exists, (bool) $message->images_exists),
            'createdAt' => self::instant($message->created_at),
            'author' => self::author($message->author),
            'group' => ['id' => (int) $message->group->getKey(), 'name' => $message->group->name],
        ];
    }

    /**
     * `cursor` is the same position already encoded, so the client echoes it back rather than
     * assembling one.
     *
     * @param  array{count: int, at: CarbonImmutable, id: int}|null  $snapshot
     * @return array{count: int, readThrough: array{at: string, id: int}, cursor: string}|null
     */
    public static function unreadSnapshot(?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        return [
            'count' => $snapshot['count'],
            'readThrough' => ['at' => self::instant($snapshot['at']), 'id' => $snapshot['id']],
            'cursor' => (string) new GroupTalkCursor($snapshot['at'], $snapshot['id']),
        ];
    }

    /** The one wire form of an instant in a talk, so every position the client compares is one shape. */
    public static function instant(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->toIso8601String();
    }

    /**
     * Tolerates a row whose File is gone, though the join cascades with it. Every surface picks from
     * the same two ladders (docs/internals/images.md, "The two ladders").
     *
     * @return array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}
     */
    public static function image(GroupMessageImage $image): array
    {
        $file = $image->file;

        return [
            'id' => $image->getKey(),
            'url' => $file?->url() ?? '',
            ...ImageLadder::of($file),
        ];
    }

    private static function noteOwners(?GroupMessage $message): void
    {
        if ($message?->images->isNotEmpty()) {
            app(FileOwners::class)->note($message);
        }
    }

    /** @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null */
    private static function author(?Member $member): ?array
    {
        return $member === null ? null : MemberRefSerializer::ref($member);
    }
}
