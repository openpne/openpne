<?php

declare(strict_types=1);

namespace App\Notifications\GroupEvent;

use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Member\MemberDisplayName;
use App\Mail\Template\MailTemplate;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\FeatureNotification;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Mails an event's author that a member joined or canceled without a comment. The feed row of the same
 * type is EventParticipationRow's (docs/internals/notifications.md, "Event participation rows").
 */
class EventParticipationNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    public const KIND = 'group_event_participation';

    /** A recipient who withdrew before delivery takes the notification with them: the queued job cannot restore the serialized Member. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly int $eventId,
        public readonly int $memberId,
        public readonly bool $joined,
    ) {}

    public static function feature(): Feature
    {
        return Feature::GroupEvent;
    }

    public function isFor(Member $recipient): bool
    {
        $event = GroupEvent::with('group')->find($this->eventId);
        $member = Member::find($this->memberId);

        return $event !== null && $member !== null
            && $event->member_id === $recipient->getKey()
            && ! $member->is($recipient)
            && ! $recipient->is_login_rejected
            && GroupEventAccess::canViewEvent($event, $recipient)
            && ! BlockLookup::hasAnyBlockBetween($recipient, $member);
    }

    /** Not asked whether the member still stands so: skipping a joining taken back would leave its cancellation told alone. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel) && $this->isFor($notifiable);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return $this->templateChannelsFor(MailTemplate::GroupEventParticipation, NotificationKind::GroupEventParticipation, $notifiable);
    }

    public function toMail(Member $notifiable): MailMessage
    {
        $event = GroupEvent::with('group')->findOrFail($this->eventId);

        return $this->mailFromTemplate(MailTemplate::GroupEventParticipation, [
            'community_name' => $event->group->name,
            'event_name' => $event->name,
            'member_name' => MemberDisplayName::of(Member::find($this->memberId)),
            'joined' => $this->joined,
            'participant_count' => $event->participantCount(),
            'url' => route('group.events.show', ['event' => $event->getKey()]),
        ]);
    }
}
