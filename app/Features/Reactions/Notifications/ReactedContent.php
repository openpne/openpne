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
use Illuminate\Database\Eloquent\Relations\Relation;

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
        $class = Relation::getMorphedModel($type);
        $model = $class === null ? null : $class::find($id);

        [$notification, $targetIds] = match (true) {
            $model instanceof TimelinePost => [TimelineReactedNotification::class, ['post_id' => $id]],
            $model instanceof Diary => [DiaryReactedNotification::class, ['diary_id' => $id]],
            $model instanceof DiaryComment => [DiaryReactedNotification::class, ['diary_id' => (int) $model->diary_id, 'comment_id' => $id]],
            $model instanceof GroupTopic => [TopicReactedNotification::class, ['topic_id' => $id]],
            $model instanceof GroupTopicComment => [TopicReactedNotification::class, ['topic_id' => (int) $model->group_topic_id, 'comment_id' => $id]],
            $model instanceof GroupEvent => [EventReactedNotification::class, ['event_id' => $id]],
            $model instanceof GroupEventComment => [EventReactedNotification::class, ['event_id' => (int) $model->group_event_id, 'comment_id' => $id]],
            $model instanceof GroupMessage => [GroupTalkReactedNotification::class, ['group_id' => (int) $model->group_id, 'message_id' => $id]],
            default => [null, null],
        };

        return $notification === null ? null : new self($model, $model->member_id === null ? null : (int) $model->member_id, $notification, $targetIds);
    }

    public function canView(Member $viewer): bool
    {
        $model = $this->model;

        return match (true) {
            $model instanceof TimelinePost => TimelineAccess::canViewThread($viewer, $model),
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

    /** A quieted room stops this as it stops the talk broadcast. */
    public function isQuietedFor(Member $recipient): bool
    {
        return $this->model instanceof GroupMessage
            && $this->model->group !== null
            && GroupTalkPermissions::notifyLevel($this->model->group, $recipient)?->isQuiet() === true;
    }
}
