<?php

namespace App\Notifications\GroupEvent;

use App\Features\Group\GroupBoardNotificationEligibility;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\Member\MemberDisplayName;
use App\Mail\Template\MailTemplate;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\FeatureNotification;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The fan-out resolves each recipient's channels once and passes them, so via() returns them
 * verbatim and gates nothing (docs/internals/notifications.md, "Broadcast fan-out").
 */
class EventCommentBroadcastNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    /** @param list<string> $channels */
    public function __construct(
        public readonly Group $group,
        public readonly GroupEvent $event,
        public readonly GroupEventComment $comment,
        public readonly Member $commenter,
        public readonly array $channels,
    ) {}

    public static function feature(): Feature
    {
        return Feature::GroupEvent;
    }

    /** SerializesModels hands this fresh rows, so the eligibility answer is delivery-time current. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && GroupBoardNotificationEligibility::canReceiveBroadcast($notifiable, $this->event, $this->commenter);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::GroupPostingNotified, [
            'community_name' => $this->group->name,
            'topic_name' => $this->event->name,
            'nickname' => MemberDisplayName::of($this->commenter),
            'body' => $this->comment->body,
            'url' => url(GroupEventCommentThread::addressOf($this->comment)),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'group_event_commented',
            'reason' => CommentReason::Group->value,
            'commenter_id' => $this->commenter->getKey(),
            'event_id' => $this->event->getKey(),
            'comment_id' => $this->comment->getKey(),
        ];
    }
}
