<?php

namespace App\Notifications\Diary;

use App\Features\Diary\DiaryAccess;
use App\Features\Diary\DiaryCommentThread;
use App\Features\Diary\DiaryNotificationEligibility;
use App\Features\Diary\DiaryTitle;
use App\Features\Member\MemberDisplayName;
use App\Mail\Template\MailTemplate;
use App\Models\Diary;
use App\Models\DiaryComment;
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

class DiaryCommentedNotification extends Notification implements CommentNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use HoldsChannels;
    use Queueable;
    use RendersMailTemplate;

    public function __construct(
        public readonly Member $commenter,
        public readonly Diary $diary,
        public readonly DiaryComment $comment,
        public readonly CommentReason $reason,
    ) {}

    public static function feature(): Feature
    {
        return Feature::Diary;
    }

    public static function relatedKind(): NotificationKind
    {
        return NotificationKind::DiaryRelatedPost;
    }

    public static function mailTemplate(): MailTemplate
    {
        return MailTemplate::DiaryCommentReceived;
    }

    public function author(): Member
    {
        return $this->commenter;
    }

    public function opensFor(Member $member): bool
    {
        return DiaryAccess::canView($member, $this->diary);
    }

    /** Asked again when it is sent, since the mail quotes the entry as it reads then: one narrowed while this was queued is not. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && DiaryNotificationEligibility::canReceive($notifiable, $this->diary, $this->commenter);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        if ($this->heldChannels !== null) {
            return $this->heldChannels;
        }

        $kind = $this->reason === CommentReason::Reply
            ? NotificationKind::DiaryReplyPost
            : self::relatedKind();

        return $this->templateChannelsFor(self::mailTemplate(), $kind, $notifiable, ['database']);
    }

    public function toMail(Member $notifiable): MailMessage
    {
        return $this->mailFromTemplate(self::mailTemplate(), [
            'member_name' => MemberDisplayName::of($this->commenter),
            'diary_title' => DiaryTitle::label($this->diary),
            'body' => $this->comment->body,
            'url' => url(DiaryCommentThread::addressOf($this->comment)),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => 'diary_commented',
            'reason' => $this->reason->value,
            'commenter_id' => $this->commenter->getKey(),
            'diary_id' => $this->diary->getKey(),
            'comment_id' => $this->comment->getKey(),
        ];
    }
}
