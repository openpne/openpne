<?php

declare(strict_types=1);

namespace App\Features\Reactions\Notifications;

use App\Features\Diary\DiaryAccess;
use App\Features\Group\GroupMembership;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Timeline\TimelineAccess;
use App\Features\Timeline\TimelineNotificationEligibility;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\Diary\DiaryReactedNotification;
use App\Notifications\GroupEvent\EventReactedNotification;
use App\Notifications\GroupTalk\GroupTalkReactedNotification;
use App\Notifications\GroupTopic\TopicReactedNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Notifications\Timeline\TimelineReactedNotification;
use Illuminate\Database\Eloquent\Model;

/** The one table saying, per reactable morph alias, whose content it is, who may see it and which row it writes. */
final class ReactedContent
{
    /**
     * @param  class-string<ReactionReceivedNotification>  $notification
     * @param  array<string, int>  $targetIds
     */
    private function __construct(
        public readonly Model $model,
        public readonly ?int $authorId,
        public readonly string $notification,
        public readonly array $targetIds,
    ) {}

    public static function find(string $type, int $id): ?self
    {
        return match ($type) {
            'timelinePost' => self::timelinePost(TimelinePost::find($id)),
            'diary' => self::diary(Diary::find($id)),
            'diaryComment' => self::diaryComment(DiaryComment::find($id)),
            'groupTopic' => self::topic(GroupTopic::find($id)),
            'groupTopicComment' => self::topicComment(GroupTopicComment::find($id)),
            'groupEvent' => self::event(GroupEvent::find($id)),
            'groupEventComment' => self::eventComment(GroupEventComment::find($id)),
            'groupMessage' => self::talkMessage(GroupMessage::find($id)),
            default => null,
        };
    }

    public function canView(Member $viewer): bool
    {
        $model = $this->model;

        return match (true) {
            $model instanceof TimelinePost => ($root = TimelineNotificationEligibility::threadRoot($model)) !== null
                && TimelineAccess::canView($viewer, $root),
            $model instanceof Diary => DiaryAccess::canView($viewer, $model),
            $model instanceof DiaryComment => $model->diary !== null && DiaryAccess::canView($viewer, $model->diary),
            $model instanceof GroupTopic => GroupTopicAccess::canViewTopic($model, $viewer),
            $model instanceof GroupTopicComment => $model->topic !== null && GroupTopicAccess::canViewTopic($model->topic, $viewer),
            $model instanceof GroupEvent => GroupEventAccess::canViewEvent($model, $viewer),
            $model instanceof GroupEventComment => $model->event !== null && GroupEventAccess::canViewEvent($model->event, $viewer),
            $model instanceof GroupMessage => $model->group !== null
                && GroupMembership::isMember($model->group, $viewer)
                && GroupTalkAccess::canView($model->group, $viewer),
            default => false,
        };
    }

    /** A muted room stops this as it stops the talk broadcast; a mention alone passes a mute. */
    public function isMutedFor(Member $recipient): bool
    {
        return $this->model instanceof GroupMessage
            && $this->model->group !== null
            && GroupTalkPermissions::isMuted($this->model->group, $recipient);
    }

    private static function timelinePost(?TimelinePost $post): ?self
    {
        return $post === null ? null : new self($post, self::author($post->member_id), TimelineReactedNotification::class, [
            'post_id' => (int) $post->getKey(),
        ]);
    }

    private static function diary(?Diary $diary): ?self
    {
        return $diary === null ? null : new self($diary, self::author($diary->member_id), DiaryReactedNotification::class, [
            'diary_id' => (int) $diary->getKey(),
        ]);
    }

    private static function diaryComment(?DiaryComment $comment): ?self
    {
        return $comment === null ? null : new self($comment, self::author($comment->member_id), DiaryReactedNotification::class, [
            'diary_id' => (int) $comment->diary_id,
            'comment_id' => (int) $comment->getKey(),
        ]);
    }

    private static function topic(?GroupTopic $topic): ?self
    {
        return $topic === null ? null : new self($topic, self::author($topic->member_id), TopicReactedNotification::class, [
            'topic_id' => (int) $topic->getKey(),
        ]);
    }

    private static function topicComment(?GroupTopicComment $comment): ?self
    {
        return $comment === null ? null : new self($comment, self::author($comment->member_id), TopicReactedNotification::class, [
            'topic_id' => (int) $comment->group_topic_id,
            'comment_id' => (int) $comment->getKey(),
        ]);
    }

    private static function event(?GroupEvent $event): ?self
    {
        return $event === null ? null : new self($event, self::author($event->member_id), EventReactedNotification::class, [
            'event_id' => (int) $event->getKey(),
        ]);
    }

    private static function eventComment(?GroupEventComment $comment): ?self
    {
        return $comment === null ? null : new self($comment, self::author($comment->member_id), EventReactedNotification::class, [
            'event_id' => (int) $comment->group_event_id,
            'comment_id' => (int) $comment->getKey(),
        ]);
    }

    private static function talkMessage(?GroupMessage $message): ?self
    {
        return $message === null ? null : new self($message, self::author($message->member_id), GroupTalkReactedNotification::class, [
            'group_id' => (int) $message->group_id,
            'message_id' => (int) $message->getKey(),
        ]);
    }

    private static function author(mixed $memberId): ?int
    {
        return $memberId === null ? null : (int) $memberId;
    }
}
