<?php

namespace App\Jobs;

use App\Features\Timeline\Queries\TimelinePostedRecipients;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\BroadcastFanout;
use App\Notifications\Settings\BroadcastChoices;
use App\Notifications\Settings\NotificationKind;
use App\Notifications\Timeline\TimelinePostedNotification;
use App\Queue\Broadcast;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The chunked walk, the single query of choices and the union of the two catalog kinds are in
 * docs/internals/notifications.md, "Broadcast fan-out".
 */
class BroadcastTimelinePosted implements Broadcast, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** @param list<int> $mentionedMemberIds the members the post named, snapshotted at dispatch time */
    public function __construct(
        public readonly int $postId,
        public readonly array $mentionedMemberIds = [],
    ) {}

    public function handle(BroadcastFanout $fanout, TimelinePostedRecipients $recipients, MailTemplateService $templates): void
    {
        // Saves the audience walk only; the send gate itself is the notification's shouldSend().
        if (! TimelinePostedNotification::feature()->enabled()) {
            return;
        }

        $post = TimelinePost::with('member')->find($this->postId);
        // Deleted before the job ran, or its author withdrew (the post would cascade, but be defensive).
        if ($post === null || $post->member === null) {
            return;
        }

        if ($recipients->viewers($post) === null) {
            return; // a private post has no audience
        }

        $author = $post->member;
        $friendIds = NotificationKind::TimelineNewPostOnlyFriends->isAvailable() ? $recipients->friendIds($author)->flip() : collect();
        // The shared posting template is admin-toggleable; resolved once per broadcast, not per recipient.
        $mailEnabled = $templates->isEnabled(MailTemplate::TimelinePostingNotified);

        $fanout->run(
            // The subtracted set is the mention snapshot the event carried, never one re-derived here, so
            // each member gets exactly one of the two notifications.
            fn () => $recipients->viewers($post)->whereNotIn('id', $this->mentionedMemberIds),
            function (EloquentCollection $members) use ($friendIds, $mailEnabled): Closure {
                $choices = BroadcastChoices::among($members->pluck('id'), [NotificationKind::TimelineNewPost, NotificationKind::TimelineNewPostOnlyFriends]);

                return fn (Member $member): array => $choices->channelsFor(
                    (int) $member->getKey(),
                    $friendIds->has($member->getKey())
                        ? [NotificationKind::TimelineNewPost, NotificationKind::TimelineNewPostOnlyFriends]
                        : [NotificationKind::TimelineNewPost],
                    canMail: $mailEnabled && $member->email !== null,
                );
            },
            fn (array $channels) => new TimelinePostedNotification($post, $author, $channels),
        );
    }
}
