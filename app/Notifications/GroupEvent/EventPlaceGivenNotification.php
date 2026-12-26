<?php

declare(strict_types=1);

namespace App\Notifications\GroupEvent;

use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\Queries\EventArrangementRecipients;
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
 * Tells a member that the place they waited for is theirs. A block does not stop it and it names nobody, as with
 * a changed date (EventArrangementRecipients): they are expected there.
 */
class EventPlaceGivenNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    public const KIND = 'group_event_place_given';

    /** A recipient who withdrew before delivery takes the notification with them: the queued job cannot restore the serialized Member. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly int $eventId) {}

    public static function feature(): Feature
    {
        return Feature::GroupEvent;
    }

    /** One who has canceled since is told nothing. */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        $event = GroupEvent::with('group')->find($this->eventId);

        return $this->featureShouldSend($notifiable, $channel) && $event !== null && EventArrangementRecipients::includes($event, $notifiable);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return $this->templateChannelsFor(MailTemplate::GroupEventPlaceGiven, NotificationKind::GroupEventPlaceGiven, $notifiable, ['database']);
    }

    public function toMail(Member $notifiable): MailMessage
    {
        $event = GroupEvent::with('group')->findOrFail($this->eventId);
        $arrangements = EventArrangements::of($event);

        return $this->mailFromTemplate(MailTemplate::GroupEventPlaceGiven, [
            'community_name' => $event->group->name,
            'event_name' => EventSlots::nameFor($event, $notifiable),
            'open_date' => $arrangements->dateLine($this->locale ?? app()->getLocale()),
            'area' => $arrangements->area,
            'url' => route('group.events.show', ['event' => $event->getKey()]),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return ['kind' => self::KIND, 'event_id' => $this->eventId];
    }
}
