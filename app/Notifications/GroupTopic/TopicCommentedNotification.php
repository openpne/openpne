<?php

namespace App\Notifications\GroupTopic;

use App\Features\Group\GroupBoardNotificationEligibility;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\GroupTopicCommentThread;
use App\Features\Member\MemberDisplayName;
use App\Mail\Template\MailTemplate;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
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

class TopicCommentedNotification extends Notification implements CommentNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use HoldsChannels;
    use Queueable;
    use RendersMailTemplate;

    public function __construct(
        public readonly Member $commenter,
        public readonly GroupTopic $topic,
        public readonly GroupTopicComment $comment,
        public readonly CommentReason $reason,
    ) {}

    public static function feature(): Feature
    {
        return Feature::GroupTopic;
    }

    public static function relatedKind(): NotificationKind
    {
        return NotificationKind::GroupTopicRelatedNewPost;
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
        return GroupTopicAccess::canViewTopic($this->topic, $member);
    }

    /** SerializesModels hands this fresh rows, so the eligibility answer is delivery-time current. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && GroupBoardNotificationEligibility::canReceive($notifiable, $this->topic, $this->commenter);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        if ($this->heldChannels !== null) {
            return $this->heldChannels;
        }

        $kind = $this->reason === CommentReason::Reply
            ? NotificationKind::GroupTopicReplyNewPost
            : self::relatedKind();

        return $this->templateChannelsFor(self::mailTemplate(), $kind, $notifiable, ['database']);
    }

    public function toMail(Member $notifiable): MailMessage
    {
        return $this->mailFromTemplate(self::mailTemplate(), [
            'community_name' => $this->topic->group->name,
            'topic_name' => $this->topic->name,
            'nickname' => MemberDisplayName::of($this->commenter),
            'body' => $this->comment->body,
            'url' => url(GroupTopicCommentThread::addressOf($this->comment)),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => 'group_topic_commented',
            'reason' => $this->reason->value,
            'commenter_id' => $this->commenter->getKey(),
            'topic_id' => $this->topic->getKey(),
            'comment_id' => $this->comment->getKey(),
        ];
    }
}
