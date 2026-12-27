<?php

namespace App\Notifications\GroupTalk;

use App\Features\GroupTalk\GroupTalkNotificationEligibility;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\Member\MemberDisplayName;
use App\Jobs\BroadcastGroupMessagePosted;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\FeatureNotification;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A message addressed to one member: it names them, or it replies to theirs. Sent by every site, also to
 * a member who wants only these from the room (docs/internals/group-talk.md, "What talk notifies").
 */
class GroupTalkMentionedNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    /**
     * An author who withdrew between the mention and its delivery takes the notification with them: the
     * queued job cannot restore the serialized Member.
     */
    public bool $deleteWhenMissingModels = true;

    /** Not readonly and not in the constructor: a job queued before an update has no value for it, and reads the default. */
    public bool $isReply = false;

    public function __construct(
        public readonly Member $author,
        public readonly GroupMessage $message,
    ) {}

    /** Later than a mention, and only while unread: people who talk back and forth in an open room are not told of each line. */
    public static function ofReply(Member $author, GroupMessage $message): self
    {
        $notification = new self($author, $message);
        $notification->isReply = true;

        return $notification->delay(now()->addSeconds(BroadcastGroupMessagePosted::GRACE_SECONDS));
    }

    public static function feature(): Feature
    {
        return Feature::GroupTalk;
    }

    /**
     * SerializesModels hands this fresh rows, so the eligibility answer is delivery-time current;
     * the feed row additionally waits on the reader's cursor (docs/internals/notifications.md,
     * "Delivery-time re-checks").
     */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && GroupTalkNotificationEligibility::canReceiveMention($notifiable, $this->group(), $this->author)
            // The author may have edited the mention out while this waited.
            && ($this->isReply || $this->message->mentions()->where('member_id', $notifiable->getKey())->exists())
            && (($channel !== 'database' && ! $this->isReply) || $this->stillUnread($notifiable));
    }

    private function stillUnread(Member $notifiable): bool
    {
        return TalkReadCursor::isBehind(
            (int) $this->message->group_id,
            (int) $notifiable->getKey(),
            CarbonImmutable::instance($this->message->created_at),
            (int) $this->message->getKey(),
        );
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        $channels = $this->templateChannelsFor($this->ownTemplate(), $this->isReply ? NotificationKind::GroupTalkReply : NotificationKind::GroupTalkMention, $notifiable, ['database']);
        $level = GroupTalkPermissions::notifyLevel($this->group(), $notifiable);
        if ($level?->isQuiet()) {
            return $channels;
        }

        // The broadcast leaves out whom this reaches, so what they chose for every message is kept here.
        return array_values(array_unique([
            ...$channels,
            ...$this->templateChannelsFor(MailTemplate::GroupTalkMessageNotified, NotificationKind::GroupTalkNewMessage, $notifiable, ['database']),
            ...($level === TalkNotifyLevel::All ? ['database'] : []),
        ]));
    }

    private function ownTemplate(): MailTemplate
    {
        return $this->isReply ? MailTemplate::GroupTalkReplyNotified : MailTemplate::GroupTalkMentionNotified;
    }

    public function toMail(Member $notifiable): MailMessage
    {
        // One turned off is mailed only as one of every message (via()), so in the words of those.
        $template = app(MailTemplateService::class)->isEnabled($this->ownTemplate()) ? $this->ownTemplate() : MailTemplate::GroupTalkMessageNotified;

        return $this->mailFromTemplate($template, [
            'member_name' => MemberDisplayName::of($this->author),
            'community_name' => $this->group()->name,
            'body' => $this->message->mailBody(),
            // Talk has no per-message screen, so the link is a place in the conversation; a message
            // deleted before the reader follows it lands them on the newest page.
            'url' => route('group.talk.show', ['group' => $this->message->group_id, 'm' => $this->message->getKey()]),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => 'group_talk_mention',
            ...($this->isReply ? ['reason' => CommentReason::Reply->value] : []),
            'author_id' => $this->author->getKey(),
            // Both ids: the feed re-checks the message still exists and the group still admits the
            // reader, and carrying the group saves hydrating it through the message at click time.
            'group_id' => $this->message->group_id,
            'message_id' => $this->message->getKey(),
        ];
    }

    private function group(): Group
    {
        return $this->message->group;
    }
}
