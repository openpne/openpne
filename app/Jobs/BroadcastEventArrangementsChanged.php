<?php

namespace App\Jobs;

use App\Features\Group\GroupNewPostFanout;
use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\Queries\EventArrangementRecipients;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\GroupEvent;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\Settings\NotificationKind;
use App\Queue\Broadcast;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Tells an event's participants that its date or place changed, off the request (see GroupNewPostFanout). */
class BroadcastEventArrangementsChanged implements Broadcast, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $eventId,
        public readonly int $editorId,
        public readonly EventArrangements $previous,
        public readonly CarbonImmutable $changedAt,
        /** @var list<int> unset in a job queued by a release without the field: read it through `??` */
        public readonly array $seated = [],
    ) {}

    public function handle(GroupNewPostFanout $fanout, EventArrangementRecipients $recipients, MailTemplateService $templates): void
    {
        // Saves the audience walk only; the send gate itself is the notification's shouldSend().
        if (! EventArrangementsChangedNotification::feature()->enabled()) {
            return;
        }

        $event = GroupEvent::with('group')->find($this->eventId);
        if ($event === null || $event->group === null) {
            return;
        }
        // Put back since: the save that did so sends its own.
        if ($this->previous->changeTo(EventArrangements::of($event)) === null) {
            return;
        }

        $fanout->run(
            fn () => $recipients->query($event, $this->editorId, $this->changedAt, $this->seated ?? []),
            null,
            NotificationKind::GroupEventArrangementsChanged,
            $templates->isEnabled(MailTemplate::GroupEventArrangementsChanged),
            fn (array $channels) => new EventArrangementsChangedNotification($event, $this->editorId, $this->previous, $channels),
        );
    }
}
