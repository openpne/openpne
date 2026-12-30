<?php

declare(strict_types=1);

namespace App\Features\Notifications\Serializers;

use App\Features\Notifications\NotificationPreview;
use App\Features\Notifications\NotificationTarget;
use App\Features\Notifications\NotificationTargetType;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Support\Stream\StreamPage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** What the MCP notification tools put on the wire (docs/internals/mcp.md, "Notifications"). */
class McpNotificationSerializer
{
    /**
     * @param  StreamPage<DatabaseNotification>  $page
     * @return array{notifications: list<array<string, mixed>>, unreadCount: int, hasOlder: bool, olderCursor: string|null}
     */
    public static function page(StreamPage $page, int $unread, Member $viewer): array
    {
        // The sentences and the excerpts are the feed's own, which decide again what the reader may still see.
        $shown = array_column(NotificationFeedSerializer::rows($page->rows, $viewer), null, 'id');

        return [
            'notifications' => $page->rows->map(fn (DatabaseNotification $row): array => self::row($row, $shown[$row->getKey()]))->values()->all(),
            'unreadCount' => $unread,
            'hasOlder' => $page->hasOlder,
            'olderCursor' => $page->olderCursor()?->__toString(),
        ];
    }

    /**
     * @param  array{label: string, excerpt: ?string, read: bool, actor: ?array{id: int, name: string, isAi: bool}}  $shown
     * @return array<string, mixed>
     */
    private static function row(DatabaseNotification $row, array $shown): array
    {
        $target = NotificationTarget::of($row);
        // These show the face of the profile they are about, and nobody who did it.
        $actor = in_array($target?->type, [NotificationTargetType::OwnProfileForm, NotificationTargetType::AiAccounts, NotificationTargetType::Settings, NotificationTargetType::AdminPanel], true) ? null : $shown['actor'];

        return [
            'notificationId' => (string) $row->getKey(),
            'text' => $shown['label'],
            'excerpt' => $shown['excerpt'],
            'read' => $shown['read'],
            'about' => self::about($target?->type),
            'aboutId' => $target === null || $target->id === 0 ? null : $target->id,
            'groupId' => NotificationPreview::id($row->data, 'group_id'),
            'memberId' => $actor['id'] ?? null,
            'memberName' => $actor['name'] ?? null,
            'memberIsAi' => $actor['isAi'] ?? null,
            'createdAt' => $row->created_at?->toIso8601String(),
        ];
    }

    /** Named as the arguments of the other tools name them. */
    private static function about(?NotificationTargetType $type): string
    {
        return match ($type) {
            NotificationTargetType::FriendRequests => 'friend-requests',
            NotificationTargetType::Member => 'member',
            NotificationTargetType::DirectMessage => 'direct-message',
            NotificationTargetType::Diary => 'diary',
            NotificationTargetType::Topic => 'topic',
            NotificationTargetType::Event => 'event',
            NotificationTargetType::Group => 'group',
            NotificationTargetType::GroupJoinRequests => 'group-join-requests',
            NotificationTargetType::TalkMessage => 'talk-message',
            NotificationTargetType::TalkRoom => 'talk-room',
            NotificationTargetType::Todos => 'todos',
            NotificationTargetType::TimelinePost => 'timeline-post',
            NotificationTargetType::AiAccounts => 'ai-accounts',
            NotificationTargetType::OwnProfileForm => 'own-profile',
            NotificationTargetType::Settings => 'settings',
            NotificationTargetType::AdminPanel => 'admin-panel',
            null => 'none',
        };
    }

    /** @return array<string, Type> */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'notifications' => $schema->array()->items($schema->object([
                'notificationId' => $schema->string()->required(),
                'text' => $schema->string()->required()->description('What happened, in the words the member reads.'),
                'excerpt' => $schema->string()->nullable()->required()->description('A little of what it is about; null when there is nothing to quote, or you may no longer read it.'),
                'read' => $schema->boolean()->required(),
                'about' => $schema->string()->enum(array_map(self::about(...), [...NotificationTargetType::cases(), null]))->required()->description('What it leads to.'),
                'aboutId' => $schema->integer()->nullable()->required()->description('The id of that. For a talk-room and for todos it is the group\'s, and a direct-message is read by memberId.'),
                'groupId' => $schema->integer()->nullable()->required()->description('The group it happened in, where it names one; read-talk-messages takes it with a talk-message.'),
                'memberId' => $schema->integer()->nullable()->required()->description('Who did it, the latest one where there are several.'),
                'memberName' => $schema->string()->nullable()->required(),
                'memberIsAi' => $schema->boolean()->nullable()->required(),
                'createdAt' => $schema->string()->nullable()->required(),
            ]))->required(),
            'unreadCount' => $schema->integer()->required()->description('Of all your notifications, not of this page.'),
            'hasOlder' => $schema->boolean()->required(),
            'olderCursor' => $schema->string()->nullable()->required(),
        ];
    }
}
