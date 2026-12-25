<?php

declare(strict_types=1);

namespace App\Listeners\AiAccount;

use App\Features\AiAccount\Calls\CallAct;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\RecordCall;
use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\GroupEvent\Events\EventPosted;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\GroupTalkNotificationEligibility;
use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Features\GroupTopic\Events\TopicPosted;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Reactions\Events\ReactionAdded;
use App\Features\Reactions\Notifications\ReactedContent;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\Feature;
use Closure;
use Throwable;

/**
 * In the groups where an owner has asked for it, all they write calls their AI account without naming it, and so does a
 * reaction to what it wrote (docs/internals/ai-calls.md, "Without naming it"). What CallAiAccount records is left to it.
 */
final class CallAiAccountOfOwner
{
    public function __construct(private readonly RecordCall $record) {}

    public function handleTalk(GroupMessagePosted $event): void
    {
        $message = $event->message;

        $this->each($event->author, (int) $message->group_id, function (Member $aiAccount) use ($event, $message): void {
            if (! self::isToAnother($event, $aiAccount)
                && GroupTalkNotificationEligibility::canReceiveMention($aiAccount, $message->group, $event->author)) {
                ($this->record)($aiAccount, $event->author, CallPlace::TalkMessage, (int) $message->getKey(), (int) $message->group_id);
            }
        });
    }

    public function handleTopic(TopicPosted $event): void
    {
        $this->onTopic($event->topic, $event->author);
    }

    public function handleTopicComment(TopicCommentPosted $event): void
    {
        $this->onTopic($event->topic, $event->commenter, (int) $event->comment->getKey());
    }

    public function handleEvent(EventPosted $event): void
    {
        $this->onEvent($event->event, $event->author);
    }

    public function handleEventComment(EventCommentPosted $event): void
    {
        $this->onEvent($event->event, $event->commenter, (int) $event->comment->getKey());
    }

    public function handleReaction(ReactionAdded $event): void
    {
        try {
            $this->onReaction($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function onReaction(ReactionAdded $event): void
    {
        if (! Feature::Mcp->enabled()) {
            return;
        }

        $content = ReactedContent::find($event->reactableType, $event->reactableId);
        $model = $content?->model;
        [$groupId, $place, $id, $comment] = match (true) {
            $model instanceof GroupMessage => [$model->group_id, CallPlace::TalkMessage, $model->getKey(), null],
            $model instanceof GroupTopic => [$model->group_id, CallPlace::Topic, $model->getKey(), null],
            $model instanceof GroupTopicComment => [$model->topic?->group_id, CallPlace::Topic, $model->group_topic_id, (int) $model->getKey()],
            $model instanceof GroupEvent => [$model->group_id, CallPlace::Event, $model->getKey(), null],
            $model instanceof GroupEventComment => [$model->event?->group_id, CallPlace::Event, $model->group_event_id, (int) $model->getKey()],
            default => [null, null, null, null],
        };
        $owner = $groupId === null ? null : Member::find($event->reactorId);
        if ($owner === null) {
            return;
        }

        $this->each($owner, (int) $groupId, function (Member $aiAccount) use ($content, $owner, $place, $id, $comment, $groupId): void {
            if ($content->authorId === (int) $aiAccount->getKey() && $content->canView($aiAccount) && ! $content->isQuietedFor($aiAccount)) {
                ($this->record)($aiAccount, $owner, $place, (int) $id, (int) $groupId, $comment, CallAct::Reacted);
            }
        });
    }

    private function onTopic(GroupTopic $topic, Member $author, ?int $comment = null): void
    {
        $this->each($author, (int) $topic->group_id, function (Member $aiAccount) use ($topic, $author, $comment): void {
            if ($topic->member_id !== $aiAccount->getKey() && GroupTopicAccess::canViewTopic($topic, $aiAccount)) {
                ($this->record)($aiAccount, $author, CallPlace::Topic, (int) $topic->getKey(), (int) $topic->group_id, $comment);
            }
        });
    }

    private function onEvent(GroupEvent $event, Member $author, ?int $comment = null): void
    {
        $this->each($author, (int) $event->group_id, function (Member $aiAccount) use ($event, $author, $comment): void {
            if ($event->member_id !== $aiAccount->getKey() && GroupEventAccess::canViewEvent($event, $aiAccount)) {
                ($this->record)($aiAccount, $author, CallPlace::Event, (int) $event->getKey(), (int) $event->group_id, $comment);
            }
        });
    }

    /** Named or answered, it has been called already; and words said to somebody else are not for it. */
    private static function isToAnother(GroupMessagePosted $event, Member $aiAccount): bool
    {
        if ($event->mentionedMemberIds !== []) {
            return true;
        }

        // One without an author was somebody's who has left.
        return $event->message->in_reply_to_id !== null
            && (int) GroupMessage::whereKey($event->message->in_reply_to_id)->value('member_id') !== (int) $event->author->getKey();
    }

    /**
     * The post stands whatever becomes of this.
     *
     * @param  Closure(Member): void  $call
     */
    private function each(Member $owner, int $groupId, Closure $call): void
    {
        try {
            if (! Feature::Mcp->enabled() || $owner->isAiAccount()) {
                return;
            }

            $hearing = GroupMember::where('group_id', $groupId)->where('hears_owner', true)
                ->whereIn('member_id', Member::where('owner_member_id', $owner->getKey())->where('is_login_rejected', false)->select('id'))
                ->with('member')->orderBy('id')->get();

            foreach ($hearing as $seat) {
                if (! BlockLookup::hasAnyBlockBetween($seat->member, $owner)) {
                    $call($seat->member);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
