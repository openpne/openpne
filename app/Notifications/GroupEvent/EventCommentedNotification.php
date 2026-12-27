<?php

namespace App\Notifications\GroupEvent;

use App\Features\Group\GroupBoardNotificationEligibility;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\Member\MemberDisplayName;
use App\Mail\Template\MailTemplate;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Member;
use App\Notifications\CommentNotification;
use App\Notifications\CommentReason;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\Concerns\HoldsChannels;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Shares the group-posting template with topics, so the event title binds its topic_name variable. */
class EventCommentedNotification extends Notification implements CommentNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use HoldsChannels;
    use Queueable;
    use RendersMailTemplate;

    public function __construct(
        public readonly Member $commenter,
        public readonly GroupEvent $event,
        public readonly GroupEventComment $comment,
        public readonly CommentReason $reason,
    ) {}

    public static function feature(): Feature
    {
        return Feature::GroupEvent;
    }

    public static function relatedKind(): NotificationKind
    {
        return NotificationKind::GroupEventRelatedNewPost;
    }

    public static function mailTemplate(): MailTemplate
    {
        return MailTemplate::GroupPostingNotified;
    }

    public function author(): Member
    {
        return $this->commenter;
    }

    public function opensFor(Member $member): bool
    {
        return GroupEventAccess::canViewEvent($this->event, $member);
    }

    /** SerializesModels hands this fresh rows, so the eligibility answer is delivery-time current. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && GroupBoardNotificationEligibility::canReceive($notifiable, $this->event, $this->commenter);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        if ($this->heldChannels !== null) {
            return $this->heldChannels;
        }

        $kind = $this->reason === CommentReason::Reply
            ? NotificationKind::GroupEventReplyNewPost
            : self::relatedKind();

        return $this->templateChannelsFor(self::mailTemplate(), $kind, $notifiable, ['database']);
    }

    public function toMail(Member $notifiable): MailMessage
    {
        return $this->mailFromTemplate(self::mailTemplate(), [
            'community_name' => $this->event->group->name,
            'topic_name' => $this->event->name,
            'nickname' => MemberDisplayName::of($this->commenter),
            'body' => $this->comment->body,
            'url' => url(GroupEventCommentThread::addressOf($this->comment)),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => 'group_event_commented',
            'reason' => $this->reason->value,
            'commenter_id' => $this->commenter->getKey(),
            'event_id' => $this->event->getKey(),
            'comment_id' => $this->comment->getKey(),
        ];
    }
}
