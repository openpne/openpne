<?php

declare(strict_types=1);

namespace App\Features\Reactions\Notifications;

use App\Features\Group\GroupMembership;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\Post\PostAccess;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Post;
use App\Models\TimelinePost;
use App\Notifications\Diary\DiaryReactedNotification;
use App\Notifications\GroupEvent\EventReactedNotification;
use App\Notifications\GroupTalk\GroupTalkReactedNotification;
use App\Notifications\GroupTopic\TopicReactedNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Notifications\Timeline\TimelineReactedNotification;
use Illuminate\Database\Eloquent\Relations\Relation;

final class ReactedContent
{
    /**
     * @param  class-string<ReactionReceivedNotification>  $notification
     * @param  array<string, int>  $targetIds
     */
    private function __construct(
        public readonly Post $model,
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

    /** A talk's message is told to the room's members alone, whoever else may read it. */
    public function canView(Member $viewer): bool
    {
        return PostAccess::canView($viewer, $this->model)
            && (! $this->model instanceof GroupMessage || GroupMembership::isMember($this->model->group, $viewer));
    }

    /** A quieted room stops this as it stops the talk broadcast. */
    public function isQuietedFor(Member $recipient): bool
    {
        return $this->model instanceof GroupMessage
            && $this->model->group !== null
            && GroupTalkPermissions::notifyLevel($this->model->group, $recipient)?->isQuiet() === true;
    }
}
