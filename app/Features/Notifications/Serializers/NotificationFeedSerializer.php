<?php

namespace App\Features\Notifications\Serializers;

use App\Features\AiAccount\OwnerDisclosure;
use App\Features\Diary\DiaryAccess;
use App\Features\Diary\DiaryCommentThread;
use App\Features\Group\GroupMembership;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupEvent\Notifications\EventParticipationNews;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\GroupTopicCommentThread;
use App\Features\Member\MemberDisplayName;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Notifications\NotificationCenterCategory;
use App\Features\Notifications\NotificationCenterRow;
use App\Features\Notifications\NotificationFeedRow;
use App\Features\Notifications\NotificationKindLabel;
use App\Features\Notifications\NotificationPreview;
use App\Features\Notifications\NotificationTarget;
use App\Features\Notifications\NotificationTargetType;
use App\Features\Notifications\Queries\ListNotificationCenterRows;
use App\Features\Notifications\ReactionRowActors;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Features\Timeline\ReplyWindow;
use App\Features\Timeline\TimelineAccess;
use App\Models\Diary;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\GroupTodo\PutInChargeNotification;
use App\Notifications\Member\AdministratorNoticeNotification;
use App\Notifications\Member\ProfileEditedByAdministratorNotification;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamProps;
use App\Support\SurfaceResolver;
use Closure;
use Illuminate\Support\Collection;
use Inertia\ScrollProp;

/**
 * Everything displayed is hydrated at render time, so a withdrawn actor degrades to a fallback label
 * rather than freezing stale text into the row.
 */
class NotificationFeedSerializer
{
    /**
     * @param  StreamPage<DatabaseNotification>  $page
     * @return ScrollProp<array{data: list<array{id: string, kind: string, contentKind: ?string, reason: ?string, label: string, excerpt: ?string, createdAt: string, read: bool, actor: ?array{id: int, name: string, imageUrl: ?string, avatarColor: ?string, isAi: bool}}>}>
     */
    public static function stream(StreamPage $page, ?StreamCursor $before, Member $viewer): ScrollProp
    {
        return StreamProps::scroll($page, self::drawer($page->rows, $viewer), $before);
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $rows
     * @return list<array{id: string, kind: string, contentKind: ?string, reason: ?string, label: string, excerpt: ?string, createdAt: string, read: bool, actor: ?array{id: int, name: string, imageUrl: ?string, avatarColor: ?string, isAi: bool}}>
     */
    public static function rows(Collection $rows, Member $viewer): array
    {
        return $rows->map(self::drawer($rows, $viewer))->values()->all();
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $rows  read together, so that a row costs no query of its own
     * @return Closure(DatabaseNotification): array<string, mixed>
     */
    private static function drawer(Collection $rows, Member $viewer): Closure
    {
        $previews = self::previews($rows, $viewer);
        $reactions = ReactionRowActors::resolve($rows);
        $actors = self::actors($rows, $reactions);

        return fn (DatabaseNotification $row): array => self::row($row, $actors, $reactions, $previews[$row->getKey()]);
    }

    /**
     * @param  StreamPage<DatabaseNotification>  $page
     * @return Collection<int, NotificationFeedRow>
     */
    public static function classicRows(StreamPage $page, Member $viewer): Collection
    {
        $previews = self::previews($page->rows, $viewer);
        $reactions = ReactionRowActors::resolve($page->rows);
        $actors = self::actors($page->rows, $reactions);

        return $page->rows->map(fn (DatabaseNotification $row): NotificationFeedRow => new NotificationFeedRow(
            id: $row->getKey(),
            label: self::label($row, $actors, $reactions, $previews[$row->getKey()]),
            excerpt: $previews[$row->getKey()]->excerpt(),
            createdAt: $row->created_at,
            read: $row->read_at !== null,
        ))->values();
    }

    /**
     * Takes the requesters whose %friend% request is still open, resolving that per row being a query per
     * row.
     *
     * @param  Collection<int, DatabaseNotification>  $rows
     * @param  array<int, bool>  $awaitingByRequester  keyed by requester id
     * @return Collection<int, NotificationCenterRow>
     */
    public static function centerRows(Collection $rows, array $awaitingByRequester, Member $viewer): Collection
    {
        $previews = self::previews($rows, $viewer);
        $reactions = ReactionRowActors::resolve($rows);
        $actors = self::actors($rows, $reactions);

        return $rows->map(function (DatabaseNotification $row) use ($actors, $reactions, $previews, $awaitingByRequester): NotificationCenterRow {
            $actor = $actors->get(self::actorIdIn($row, $reactions));
            $category = NotificationCenterCategory::for($row->data['kind'] ?? null);

            return new NotificationCenterRow(
                id: $row->getKey(),
                label: self::label($row, $actors, $reactions, $previews[$row->getKey()]),
                category: $category,
                read: $row->read_at !== null,
                actorId: $actor?->getKey(),
                actorName: MemberDisplayName::of($actor),
                actorAvatar: $actor?->avatar?->file,
                awaitingDecision: $category === NotificationCenterCategory::Friend
                    && isset($awaitingByRequester[ListNotificationCenterRows::requesterId($row) ?? 0]),
            );
        })->values();
    }

    /**
     * The member the row is "about" (its avatar/name), or null for unknown kinds and for a reaction row,
     * whose member is decided per page by ReactionRowActors.
     */
    public static function actorId(DatabaseNotification $row): ?int
    {
        $data = $row->data;

        return match ($data['kind'] ?? null) {
            'friend_requested' => $data['requester_id'] ?? null,
            'friend_request_accepted' => $data['accepter_id'] ?? null,
            'direct_message_received' => $data['sender_id'] ?? null,
            'diary_commented', 'group_topic_commented', 'group_event_commented' => $data['commenter_id'] ?? null,
            'timeline_replied' => $data['replier_id'] ?? null,
            'group_joined' => $data['new_member_id'] ?? null,
            'group_admin_transfer_requested', 'group_join_requested' => $data['requester_id'] ?? null,
            'group_sub_admin_appointed' => $data['appointer_id'] ?? null,
            'diary_posted', 'group_talk_mention', 'group_talk_new_message', 'group_topic_posted', 'group_event_posted', 'timeline_mentioned', 'timeline_posted' => $data['author_id'] ?? null,
            EventArrangementsChangedNotification::KIND => $data['editor_id'] ?? null,
            PutInChargeNotification::KIND => $data['by_id'] ?? null,
            EventParticipationNotification::KIND => EventParticipationNews::fromRow($data)->newestId(),
            // About the reader's own accounts, so the row wears the reader's own face.
            OwnerDisclosure::NOTIFICATION, 'account_security', AdministratorNoticeNotification::KIND => (int) $row->notifiable_id,
            ProfileEditedByAdministratorNotification::KIND => (int) ($data['ai_account_id'] ?? $row->notifiable_id),
            default => null,
        };
    }

    /** @param  array<string, array{actorId: ?int, others: int, hidden: bool}>  $reactions */
    private static function actorIdIn(DatabaseNotification $row, array $reactions): ?int
    {
        return array_key_exists($row->getKey(), $reactions) ? $reactions[$row->getKey()]['actorId'] : self::actorId($row);
    }

    /**
     * Where opening the row lands, or null when there is nowhere sensible to go (unknown kind, or
     * a target that no longer exists) — the controller then returns to the feed.
     */
    public static function targetUrl(DatabaseNotification $row): ?string
    {
        $target = NotificationTarget::of($row);

        // Which entity the row names is NotificationTarget's table; whether it still exists and the
        // reader may still see it is asked here, at click time.
        return match ($target?->type) {
            NotificationTargetType::FriendRequests => '/friend/requests',
            NotificationTargetType::Member => self::profileUrl($target->id),
            NotificationTargetType::DirectMessage => self::directMessageUrl($row, $target->id),
            NotificationTargetType::Diary => self::diaryUrl($row, $target->id),
            NotificationTargetType::Topic => self::topicUrl($row, $target->id),
            NotificationTargetType::Event => self::eventUrl($row, $target->id),
            NotificationTargetType::Group => self::groupUrl($target->id),
            NotificationTargetType::GroupJoinRequests => self::groupJoinRequestsUrl($row, $target->id),
            NotificationTargetType::TalkMessage => self::groupTalkUrl($row, $target->id),
            NotificationTargetType::TalkRoom => self::groupTalkRoomUrl($row, $target->id),
            NotificationTargetType::Todos => self::todoUrl($row, $target->id),
            NotificationTargetType::TimelinePost => self::timelineUrl($row, $target->id),
            NotificationTargetType::AiAccounts => '/member/config/ai',
            NotificationTargetType::OwnProfileForm => '/member/edit/profile',
            NotificationTargetType::Settings => PasswordHelpers::isAbout($row->data['reason'] ?? null) ? PasswordHelp::settingsUrl() : '/member/config',
            NotificationTargetType::AdminPanel => ($row->data['reason'] ?? null) === 'seats_requested' ? '/admin' : '/admin/members',
            null => null,
        };
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $rows
     * @param  array<string, array{actorId: ?int, others: int, hidden: bool}>  $reactions
     * @return Collection<int, Member>
     */
    private static function actors(Collection $rows, array $reactions): Collection
    {
        $ids = $rows->map(fn (DatabaseNotification $row): ?int => self::actorIdIn($row, $reactions))->filter()->unique();

        return Member::with('avatar.file')->findMany($ids)->keyBy(fn (Member $member): int => $member->getKey());
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $rows
     * @return array<string, NotificationPreview> keyed by row id
     */
    private static function previews(Collection $rows, Member $viewer): array
    {
        return NotificationPreview::forMany(
            // A column that does not hold an object reads as a row about nothing, as its label does.
            $rows->mapWithKeys(static fn (DatabaseNotification $row): array => [$row->getKey() => is_array($row->data) ? $row->data : []])->all(),
            $viewer,
        );
    }

    /**
     * @param  Collection<int, Member>  $actors
     * @param  array<string, array{actorId: ?int, others: int, hidden: bool}>  $reactions
     * @return array{id: string, kind: string, contentKind: ?string, reason: ?string, label: string, excerpt: ?string, createdAt: string, read: bool, actor: ?array{id: int, name: string, imageUrl: ?string, avatarColor: ?string, isAi: bool}}
     */
    private static function row(DatabaseNotification $row, Collection $actors, array $reactions, NotificationPreview $preview): array
    {
        $actor = $actors->get(self::actorIdIn($row, $reactions));

        return [
            'id' => $row->getKey(),
            'kind' => $row->data['kind'] ?? 'unknown',
            'contentKind' => self::contentKindOf($row),
            'reason' => $row->data['reason'] ?? null,
            'label' => self::label($row, $actors, $reactions, $preview),
            'excerpt' => $preview->excerpt(),
            'createdAt' => $row->created_at?->toISOString() ?? '',
            'read' => $row->read_at !== null,
            'actor' => $actor === null ? null : MemberRefSerializer::ref($actor),
        ];
    }

    private static function contentKindOf(DatabaseNotification $row): ?string
    {
        return match (NotificationTarget::of($row)?->type) {
            NotificationTargetType::FriendRequests, NotificationTargetType::Member, NotificationTargetType::AiAccounts, NotificationTargetType::OwnProfileForm, NotificationTargetType::Settings, NotificationTargetType::AdminPanel => 'member',
            NotificationTargetType::DirectMessage => 'directMessage',
            NotificationTargetType::Diary => 'diary',
            NotificationTargetType::Topic => 'topic',
            NotificationTargetType::Event => 'event',
            NotificationTargetType::Group, NotificationTargetType::GroupJoinRequests => 'group',
            NotificationTargetType::TalkMessage, NotificationTargetType::TalkRoom => 'talk',
            NotificationTargetType::Todos => 'todo',
            NotificationTargetType::TimelinePost => 'timeline',
            null => null,
        };
    }

    /**
     * @param  Collection<int, Member>  $actors
     * @param  array<string, array{actorId: ?int, others: int, hidden: bool}>  $reactions
     */
    private static function label(DatabaseNotification $row, Collection $actors, array $reactions, NotificationPreview $preview): string
    {
        $reaction = $reactions[$row->getKey()] ?? null;
        if ($reaction !== null) {
            return NotificationKindLabel::reaction(
                $row->data['reactable_type'] ?? null,
                MemberDisplayName::of($actors->get($reaction['actorId'])),
                $reaction['others'],
                $reaction['hidden'],
                $preview->groupName,
            );
        }

        $data = $row->data;
        if (($data['kind'] ?? null) === OwnerDisclosure::NOTIFICATION && is_string($data['shown_from'] ?? null)) {
            return NotificationKindLabel::aiOwnerShown($data['shown_from']);
        }

        if (($data['kind'] ?? null) === ProfileEditedByAdministratorNotification::KIND) {
            return NotificationKindLabel::profileEdited($data, MemberDisplayName::of($actors->get(self::actorId($row))));
        }

        if (($data['kind'] ?? null) === 'account_security') {
            return NotificationKindLabel::accountSecurity($data);
        }

        if (($data['kind'] ?? null) === AdministratorNoticeNotification::KIND) {
            return NotificationKindLabel::administratorNotice($data);
        }

        if (($data['kind'] ?? null) === EventParticipationNotification::KIND) {
            return NotificationKindLabel::eventParticipation(EventParticipationNews::fromRow($data), MemberDisplayName::of($actors->get(self::actorId($row))), $preview->groupName);
        }

        return NotificationKindLabel::for(
            $row->data['kind'] ?? null,
            $row->data['reason'] ?? null,
            MemberDisplayName::of($actors->get(self::actorId($row))),
            $preview->groupName,
        );
    }

    private static function profileUrl(int $memberId): ?string
    {
        if (! Member::whereKey($memberId)->exists()) {
            return null;
        }

        return '/member/'.$memberId;
    }

    /** A dissolved community counts as gone; the recipient is an admin, so no extra view gate. */
    private static function groupUrl(int $groupId): ?string
    {
        if (! Group::whereKey($groupId)->exists()) {
            return null;
        }

        return '/groups/'.$groupId;
    }

    /** The page 404s for anyone but an admin, so a recipient who has since handed the group over counts as gone. */
    private static function groupJoinRequestsUrl(DatabaseNotification $row, int $groupId): ?string
    {
        $group = Group::find($groupId);
        if ($group === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);

        return $viewer !== null && GroupMembership::isAdmin($group, $viewer)
            ? '/groups/'.$group->getKey().'/members/pending'
            : null;
    }

    /**
     * A deleted diary — or one the recipient can no longer view — counts as gone. A row about a comment
     * opens the page of the thread it is on, at the comment; once that is deleted, the diary.
     */
    private static function diaryUrl(DatabaseNotification $row, int $diaryId): ?string
    {
        $diary = Diary::find($diaryId);
        if ($diary === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);
        $comment = $diary->comments()->find(NotificationPreview::id($row->data, 'comment_id'));

        return $viewer !== null && DiaryAccess::canView($viewer, $diary)
            ? ($comment === null ? '/diary/'.$diary->getKey() : DiaryCommentThread::addressOf($comment))
            : null;
    }

    /** A deleted topic — or one whose board the recipient can no longer read — counts as gone. Comments as in diaryUrl. */
    private static function topicUrl(DatabaseNotification $row, int $topicId): ?string
    {
        $topic = GroupTopic::find($topicId);
        if ($topic === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);
        $comment = $topic->comments()->find(NotificationPreview::id($row->data, 'comment_id'));

        return $viewer !== null && GroupTopicAccess::canViewTopic($topic, $viewer)
            ? ($comment === null ? '/topics/'.$topic->getKey() : GroupTopicCommentThread::addressOf($comment))
            : null;
    }

    private static function eventUrl(DatabaseNotification $row, int $eventId): ?string
    {
        $event = GroupEvent::find($eventId);
        if ($event === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);
        $comment = $event->comments()->find(NotificationPreview::id($row->data, 'comment_id'));

        return $viewer !== null && GroupEventAccess::canViewEvent($event, $viewer)
            ? ($comment === null ? '/events/'.$event->getKey() : GroupEventCommentThread::addressOf($comment))
            : null;
    }

    /**
     * Talk has no per-message screen, so the anchor (`?m=`) is a place in the conversation rather than a
     * permalink.
     */
    private static function groupTalkUrl(DatabaseNotification $row, int $messageId): ?string
    {
        $message = GroupMessage::find($messageId);
        if ($message === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);
        $group = $message->group;

        return $viewer !== null && $group !== null && GroupTalkAccess::canView($group, $viewer)
            ? '/groups/'.$group->getKey().'/talk?m='.$message->getKey()
            : null;
    }

    /**
     * No `?m=`: the row stands for everything said since the member last looked, and talk opens on the
     * unread boundary.
     */
    private static function groupTalkRoomUrl(DatabaseNotification $row, int $groupId): ?string
    {
        $group = Group::find($groupId);
        if ($group === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);

        return $viewer !== null && GroupTalkAccess::canView($group, $viewer)
            ? '/groups/'.$group->getKey().'/talk'
            : null;
    }

    /** Opened at the to-do; one that is gone by now leaves the group's others. */
    private static function todoUrl(DatabaseNotification $row, int $groupId): ?string
    {
        $group = Group::find($groupId);
        $viewer = Member::find($row->notifiable_id);

        if ($group === null || $viewer === null || ! GroupTodoAccess::canUse($group, $viewer)) {
            return null;
        }

        $todo = NotificationPreview::id($row->data, 'todo_id');

        // The group's list is Modern alone, the member's own page is not.
        return (SurfaceResolver::resolve(request(), 'group') === SurfaceResolver::CLASSIC ? '/todo' : '/groups/'.$group->getKey().'/todo')
            ."?todo={$todo}#todo-{$todo}";
    }

    /**
     * A deleted post — or a thread the recipient can no longer view — counts as gone. A row
     * about a reply opens its thread at that reply; the whole thread is one audience, which is also
     * what the clearance is read against.
     */
    private static function timelineUrl(DatabaseNotification $row, int $postId): ?string
    {
        $post = TimelinePost::find($postId);
        $root = $post === null || $post->in_reply_to_id === null ? $post : $post->parent;
        if ($root === null) {
            return null;
        }

        $viewer = Member::find($row->notifiable_id);

        return $viewer !== null && TimelineAccess::canView($viewer, $root)
            ? ReplyWindow::address($post, absolute: false)
            : null;
    }

    /**
     * The read page 404s unless the viewer still holds a live inbox receipt (ShowDirectMessage's
     * Receive-box predicate), so a trashed/purged message counts as gone.
     */
    private static function directMessageUrl(DatabaseNotification $row, int $messageId): ?string
    {
        $stillInInbox = DirectMessageRecipient::query()->ofDelivered()->recipientLive()
            ->where('recipient_id', $row->notifiable_id)
            ->where('direct_message_id', $messageId)
            ->exists();

        return $stillInInbox ? '/message/read/'.$messageId : null;
    }
}
