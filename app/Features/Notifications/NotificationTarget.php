<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Features\AiAccount\OwnerDisclosure;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\Diary\DiaryReactedNotification;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\Friend\FriendRequestAcceptedNotification;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Notifications\Group\AdminTransferRequestedNotification;
use App\Notifications\Group\GroupJoinedNotification;
use App\Notifications\Group\GroupJoinRequestedNotification;
use App\Notifications\Group\JoinRequestApprovedNotification;
use App\Notifications\Group\SubAdminAppointedNotification;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\GroupEvent\EventCommentBroadcastNotification;
use App\Notifications\GroupEvent\EventCommentedNotification;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\GroupEvent\EventPlaceGivenNotification;
use App\Notifications\GroupEvent\EventPostedNotification;
use App\Notifications\GroupEvent\EventReactedNotification;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Notifications\GroupTodo\PutInChargeNotification;
use App\Notifications\GroupTopic\TopicCommentBroadcastNotification;
use App\Notifications\GroupTopic\TopicCommentedNotification;
use App\Notifications\GroupTopic\TopicPostedNotification;
use App\Notifications\GroupTopic\TopicReactedNotification;
use App\Notifications\Member\AccountSecurityNotification;
use App\Notifications\Member\AdministratorNoticeNotification;
use App\Notifications\Member\ExternalAccountConnectedNotification;
use App\Notifications\Member\MfaCodesPausedNotification;
use App\Notifications\Member\MfaDisabledNotification;
use App\Notifications\Member\MfaEnabledNotification;
use App\Notifications\Member\MfaLoginCodesPausedNotification;
use App\Notifications\Member\NewBrowserLoginNotification;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use App\Notifications\Member\PasswordChangedNotification;
use App\Notifications\Member\ProfileEditedByAdministratorNotification;
use App\Notifications\Member\SecondStepFailedNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Notifications\Timeline\TimelineMentionedNotification;
use App\Notifications\Timeline\TimelinePostedNotification;
use App\Notifications\Timeline\TimelineReactedNotification;
use App\Notifications\Timeline\TimelineRepliedNotification;

/**
 * The single table saying which `data` ids each kind points at, read by the URL a row opens, by the rule
 * that reading that target marks the row read and by the row's mark, so a row can never open one place
 * and be consumed or marked as another.
 */
final class NotificationTarget
{
    private function __construct(
        public readonly NotificationTargetType $type,
        /** The entity the target names or whose page it is; 0 for a page of the reader's own. */
        public readonly int $id,
    ) {}

    /** The target a row points at, or null for an unknown kind or a row missing its id. */
    public static function of(DatabaseNotification $row): ?self
    {
        $data = $row->data;

        return match ($data['kind'] ?? null) {
            'friend_requested' => self::friendRequests(),
            'friend_request_accepted' => self::at(NotificationTargetType::Member, $data['accepter_id'] ?? null),
            'direct_message_received' => self::at(NotificationTargetType::DirectMessage, $data['direct_message_id'] ?? null),
            'diary_commented', 'diary_posted' => self::at(NotificationTargetType::Diary, $data['diary_id'] ?? null),
            'group_topic_commented', 'group_topic_posted' => self::at(NotificationTargetType::Topic, $data['topic_id'] ?? null),
            'group_event_commented', 'group_event_posted', EventArrangementsChangedNotification::KIND, EventParticipationNotification::KIND, EventPlaceGivenNotification::KIND => self::at(NotificationTargetType::Event, $data['event_id'] ?? null),
            'group_joined', 'group_join_approved', 'group_admin_transfer_requested', 'group_sub_admin_appointed' => self::at(NotificationTargetType::Group, $data['group_id'] ?? null),
            'group_join_requested' => self::at(NotificationTargetType::GroupJoinRequests, $data['group_id'] ?? null),
            'group_talk_mention' => self::at(NotificationTargetType::TalkMessage, $data['message_id'] ?? null),
            'group_talk_new_message' => self::at(NotificationTargetType::TalkRoom, $data['group_id'] ?? null),
            PutInChargeNotification::KIND => self::at(NotificationTargetType::Todos, $data['group_id'] ?? null),
            'timeline_mentioned', 'timeline_posted', 'timeline_replied' => self::at(NotificationTargetType::TimelinePost, $data['post_id'] ?? null),
            ReactionReceivedNotification::KIND => self::reacted($data),
            OwnerDisclosure::NOTIFICATION => self::aiAccounts(),
            ProfileEditedByAdministratorNotification::KIND => ($data['ai_account_id'] ?? null) === null ? new self(NotificationTargetType::OwnProfileForm, 0) : self::aiAccounts(),
            'account_security' => self::accountSecurity(),
            AdministratorNoticeNotification::KIND => new self(NotificationTargetType::AdminPanel, 0),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $data */
    private static function reacted(array $data): ?self
    {
        return match ($data['reactable_type'] ?? null) {
            'timelinePost' => self::at(NotificationTargetType::TimelinePost, $data['post_id'] ?? null),
            'diary', 'diaryComment' => self::at(NotificationTargetType::Diary, $data['diary_id'] ?? null),
            'groupTopic', 'groupTopicComment' => self::at(NotificationTargetType::Topic, $data['topic_id'] ?? null),
            'groupEvent', 'groupEventComment' => self::at(NotificationTargetType::Event, $data['event_id'] ?? null),
            'groupMessage' => self::at(NotificationTargetType::TalkMessage, $data['message_id'] ?? null),
            default => null,
        };
    }

    public static function friendRequests(): self
    {
        return new self(NotificationTargetType::FriendRequests, 0);
    }

    public static function member(int $id): self
    {
        return new self(NotificationTargetType::Member, $id);
    }

    public static function diary(int $id): self
    {
        return new self(NotificationTargetType::Diary, $id);
    }

    public static function topic(int $id): self
    {
        return new self(NotificationTargetType::Topic, $id);
    }

    public static function event(int $id): self
    {
        return new self(NotificationTargetType::Event, $id);
    }

    public static function group(int $id): self
    {
        return new self(NotificationTargetType::Group, $id);
    }

    /** A group's pending-request page, which every request to that group points at. */
    public static function groupJoinRequests(int $groupId): self
    {
        return new self(NotificationTargetType::GroupJoinRequests, $groupId);
    }

    public static function todos(int $groupId): self
    {
        return new self(NotificationTargetType::Todos, $groupId);
    }

    public static function timelinePost(int $id): self
    {
        return new self(NotificationTargetType::TimelinePost, $id);
    }

    public static function accountSecurity(): self
    {
        return new self(NotificationTargetType::Settings, 0);
    }

    /** The reader's own list of AI accounts. */
    public static function aiAccounts(): self
    {
        return new self(NotificationTargetType::AiAccounts, 0);
    }

    /** Identity for equality matching — the pair is the whole value. */
    public function key(): string
    {
        return $this->type->name.':'.$this->id;
    }

    /**
     * `notifications.type` is what a row is narrowed by everywhere (`data` is a TEXT column with no path
     * index), so this is what keeps a community page from sweeping the room's talk row beside it.
     *
     * @return list<string> notification classes, or the bare type of a row no class writes
     */
    public function classes(): array
    {
        return match ($this->type) {
            NotificationTargetType::FriendRequests => [FriendRequestedNotification::class],
            NotificationTargetType::Member => [FriendRequestAcceptedNotification::class],
            NotificationTargetType::DirectMessage => [DirectMessageReceivedNotification::class],
            NotificationTargetType::Diary => [DiaryCommentedNotification::class, DiaryPostedNotification::class, DiaryReactedNotification::class],
            NotificationTargetType::Topic => [TopicCommentedNotification::class, TopicCommentBroadcastNotification::class, TopicPostedNotification::class, TopicReactedNotification::class],
            NotificationTargetType::Event => [EventArrangementsChangedNotification::class, EventCommentedNotification::class, EventCommentBroadcastNotification::class, EventParticipationNotification::class, EventPlaceGivenNotification::class, EventPostedNotification::class, EventReactedNotification::class],
            NotificationTargetType::Group => [GroupJoinedNotification::class, AdminTransferRequestedNotification::class, JoinRequestApprovedNotification::class, SubAdminAppointedNotification::class],
            NotificationTargetType::GroupJoinRequests => [GroupJoinRequestedNotification::class],
            NotificationTargetType::TalkMessage => [GroupTalkMentionedNotification::class],
            NotificationTargetType::TalkRoom => [GroupTalkMessagePostedNotification::class],
            NotificationTargetType::Todos => [PutInChargeNotification::class],
            NotificationTargetType::TimelinePost => [TimelineMentionedNotification::class, TimelinePostedNotification::class, TimelineReactedNotification::class, TimelineRepliedNotification::class],
            NotificationTargetType::AiAccounts => [OwnerDisclosure::NOTIFICATION, ProfileEditedByAdministratorNotification::class],
            NotificationTargetType::OwnProfileForm => [ProfileEditedByAdministratorNotification::class],
            NotificationTargetType::AdminPanel => [AdministratorNoticeNotification::class],
            NotificationTargetType::Settings => [AccountSecurityNotification::class, ExternalAccountConnectedNotification::class, MfaCodesPausedNotification::class, MfaDisabledNotification::class, MfaEnabledNotification::class, MfaLoginCodesPausedNotification::class, NewBrowserLoginNotification::class, PasskeyRegisteredNotification::class, PasskeyRemovedNotification::class, PasswordChangedNotification::class, SecondStepFailedNotification::class],
        };
    }

    private static function at(NotificationTargetType $type, mixed $id): ?self
    {
        return $id === null ? null : new self($type, (int) $id);
    }
}
