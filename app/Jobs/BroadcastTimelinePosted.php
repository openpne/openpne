<?php

namespace App\Jobs;

use App\Features\Timeline\Queries\TimelinePostedRecipients;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\TimelinePost;
use App\Notifications\Settings\BroadcastChoices;
use App\Notifications\Settings\NotificationKind;
use App\Notifications\Timeline\TimelinePostedNotification;
use App\Queue\Broadcast;
use App\Queue\JobTable;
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

    private const CHUNK = 1000;

    /** @param list<int> $mentionedMemberIds the members the post named, snapshotted at dispatch time */
    public function __construct(
        public readonly int $postId,
        public readonly array $mentionedMemberIds = [],
    ) {}

    public function handle(TimelinePostedRecipients $recipients, MailTemplateService $templates): void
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

        $audience = $recipients->viewers($post);
        if ($audience === null) {
            return; // a private post has no audience
        }

        // The subtracted set is the mention snapshot the event carried, never one re-derived here, so
        // each member gets exactly one of the two notifications.
        $audience->whereNotIn('id', $this->mentionedMemberIds);

        $author = $post->member;
        $friendIds = NotificationKind::TimelineNewPostOnlyFriends->isAvailable() ? $recipients->friendIds($author)->flip() : collect();
        // The shared posting template is admin-toggleable; resolved once per broadcast, not per recipient.
        $mailEnabled = $templates->isEnabled(MailTemplate::TimelinePostingNotified);

        $audience->select('id', 'email', 'locale', 'owner_member_id')
            ->chunkById(self::CHUNK, function (EloquentCollection $members) use ($post, $author, $friendIds, $mailEnabled): void {
                $choices = BroadcastChoices::among($members->pluck('id'), [NotificationKind::TimelineNewPost, NotificationKind::TimelineNewPostOnlyFriends]);

                JobTable::commitTogether(function () use ($members, $choices, $post, $author, $friendIds, $mailEnabled): void {
                    foreach ($members as $member) {
                        $kinds = $friendIds->has($member->getKey())
                            ? [NotificationKind::TimelineNewPost, NotificationKind::TimelineNewPostOnlyFriends]
                            : [NotificationKind::TimelineNewPost];
                        $channels = $choices->channelsFor((int) $member->getKey(), $kinds, canMail: $mailEnabled && $member->email !== null);
                        if ($channels === []) {
                            continue;
                        }

                        $member->notify(
                            (new TimelinePostedNotification($post, $author, $channels))
                                ->locale($member->locale ?? (string) config('app.locale')),
                        );
                    }
                });
            });
    }
}
