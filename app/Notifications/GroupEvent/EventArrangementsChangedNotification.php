<?php

namespace App\Notifications\GroupEvent;

use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\Queries\EventArrangementRecipients;
use App\Mail\Template\MailTemplate;
use App\Models\GroupEvent;
use App\Models\Member;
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
class EventArrangementsChangedNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    public const KIND = 'group_event_arrangements_changed';

    /** An event deleted before delivery takes the notification with it. */
    public bool $deleteWhenMissingModels = true;

    /** @param list<string> $channels */
    public function __construct(
        public readonly GroupEvent $event,
        public readonly int $editorId,
        public readonly EventArrangements $previous,
        public readonly array $channels,
    ) {}

    public static function feature(): Feature
    {
        return Feature::GroupEvent;
    }

    /**
     * SerializesModels hands this a fresh event, so a member who has since cancelled, or a change that
     * has since been put back, sends nothing.
     */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && $this->previous->changeTo(EventArrangements::of($this->event)) !== null
            && EventArrangementRecipients::includes($this->event, $notifiable);
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return $this->channels;
    }

    public function toMail(Member $notifiable): MailMessage
    {
        $current = EventArrangements::of($this->event);
        $locale = $this->locale ?? app()->getLocale();

        return $this->mailFromTemplate(MailTemplate::GroupEventArrangementsChanged, [
            'community_name' => $this->event->group->name,
            'event_name' => $this->event->name,
            'open_date' => $current->dateLine($locale),
            'area' => $current->area,
            'previous_open_date' => $this->previous->dateLine($locale),
            'previous_area' => $this->previous->area,
            'url' => route('group.events.show', ['event' => $this->event->getKey()]),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        $editor = Member::find($this->editorId);

        return [
            'kind' => self::KIND,
            'reason' => $this->previous->changeTo(EventArrangements::of($this->event))?->value,
            // Only the face beside the row; one side of a block is not shown the other's.
            'editor_id' => $editor === null || BlockLookup::hasAnyBlockBetween($notifiable, $editor) ? null : $this->editorId,
            'event_id' => $this->event->getKey(),
        ];
    }
}
