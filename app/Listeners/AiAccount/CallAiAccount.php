<?php

declare(strict_types=1);

namespace App\Listeners\AiAccount;

use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\RecordCall;
use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\GroupTalkNotificationEligibility;
use App\Features\GroupTalk\Queries\RepliedToMember;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\CommentReason;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;

/**
 * What counts as calling an AI account: the notifications that address one member, whose own rules on blocks, membership and
 * features have been asked by then, and an answer to its message in a talk, whose notification waits a while and is dropped once the message is read.
 */
final class CallAiAccount
{
    public function __construct(
        private readonly RecordCall $record,
        private readonly RepliedToMember $repliedTo,
    ) {}

    public function handleNotification(NotificationSent $event): void
    {
        $row = $event->response;

        if ($event->channel !== 'database' || ! $row instanceof DatabaseNotification
            || ! $event->notifiable instanceof Member || ! $event->notifiable->isAiAccount()) {
            return;
        }

        $data = $row->data;
        $ofItsOwn = ($data['reason'] ?? null) === CommentReason::Reply->value;
        $call = match ($data['kind'] ?? null) {
            // A reply has called it already, in handleTalkAnswer().
            'group_talk_mention' => $ofItsOwn ? null : [CallPlace::TalkMessage, $data['message_id'], $data['author_id'], $data['group_id']],
            'direct_message_received' => [CallPlace::DirectMessage, $data['direct_message_id'], $data['sender_id']],
            'timeline_mentioned' => [CallPlace::TimelinePost, $data['post_id'], $data['author_id']],
            'timeline_replied' => $ofItsOwn ? [CallPlace::TimelinePost, $data['post_id'], $data['replier_id']] : null,
            'diary_commented' => $ofItsOwn ? [CallPlace::Diary, $data['diary_id'], $data['commenter_id'], null, $data['comment_id']] : null,
            'group_topic_commented' => $ofItsOwn ? [CallPlace::Topic, $data['topic_id'], $data['commenter_id'], null, $data['comment_id']] : null,
            'group_event_commented' => $ofItsOwn ? [CallPlace::Event, $data['event_id'], $data['commenter_id'], null, $data['comment_id']] : null,
            default => null,
        };

        if ($call !== null) {
            [$place, $id, $caller, $group, $comment] = [...$call, null, null];
            $this->record($event->notifiable, Member::find($caller), $place, (int) $id, $group, $comment);
        }
    }

    public function handleTalkAnswer(GroupMessagePosted $event): void
    {
        $message = $event->message;
        $author = ($this->repliedTo)($event);
        if ($author === null || ! $author->isAiAccount()
            || ! GroupTalkNotificationEligibility::canReceiveMention($author, $message->group, $event->author)) {
            return;
        }

        $this->record($author, $event->author, CallPlace::TalkMessage, (int) $message->getKey(), (int) $message->group_id, null);
    }

    /** The post stands whatever becomes of this. */
    private function record(Member $aiAccount, ?Member $caller, CallPlace $place, int $id, ?int $group, ?int $comment): void
    {
        try {
            ($this->record)($aiAccount, $caller, $place, $id, $group, $comment);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
