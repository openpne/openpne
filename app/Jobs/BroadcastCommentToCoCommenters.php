<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\Template\MailTemplateService;
use App\Models\Member;
use App\Notifications\BroadcastFanout;
use App\Notifications\CoCommenters;
use App\Notifications\CommentNotification;
use App\Notifications\FeatureNotificationMap;
use App\Notifications\Settings\BroadcastChoices;
use App\Queue\Broadcast;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the members already in a thread of a new comment, off the request: told one by one in it, the commenter
 * waited for a queued job for each channel of each (docs/internals/notifications.md, "Broadcast fan-out").
 */
class BroadcastCommentToCoCommenters implements Broadcast, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** The comment, or what it was on, was deleted before the job ran. */
    public bool $deleteWhenMissingModels = true;

    /** @param  list<int>  $memberIds  the co-commenters, snapshotted when the comment was posted */
    public function __construct(
        public readonly CommentNotification&Notification $notification,
        public readonly array $memberIds,
    ) {}

    public function handle(BroadcastFanout $fanout, MailTemplateService $templates): void
    {
        $notification = $this->notification;
        if (! FeatureNotificationMap::enabled($notification::class)) {
            return;
        }

        $kind = $notification::relatedKind();
        $mailEnabled = $templates->isEnabled($notification::mailTemplate());

        $fanout->run(
            fn () => CoCommenters::reachedBy($this->memberIds, $notification->author()),
            function (EloquentCollection $members) use ($notification, $kind, $mailEnabled): Closure {
                $opens = $members->filter($notification->opensFor(...))->modelKeys();
                $opens = array_flip($opens);
                $choices = BroadcastChoices::among($members->pluck('id'), [$kind]);

                return fn (Member $member): array => isset($opens[$member->getKey()])
                    ? $choices->channelsFor((int) $member->getKey(), [$kind], canMail: $mailEnabled && $member->email !== null)
                    : [];
            },
            fn (array $channels) => (clone $notification)->on($channels),
        );
    }
}
