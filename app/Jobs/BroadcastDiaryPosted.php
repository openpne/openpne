<?php

namespace App\Jobs;

use App\Features\Diary\Queries\DiaryPostedRecipients;
use App\Models\Diary;
use App\Models\Member;
use App\Notifications\BroadcastFanout;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\Settings\BroadcastChoices;
use App\Notifications\Settings\NotificationKind;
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
class BroadcastDiaryPosted implements Broadcast, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly int $diaryId) {}

    public function handle(BroadcastFanout $fanout, DiaryPostedRecipients $recipients): void
    {
        // Saves the audience walk only; the send gate itself is the notification's shouldSend().
        if (! DiaryPostedNotification::feature()->enabled()) {
            return;
        }

        $diary = Diary::with('member')->find($this->diaryId);
        // Deleted before the job ran, or its author withdrew (the diary would cascade, but be defensive).
        if ($diary === null || $diary->member === null) {
            return;
        }

        if ($recipients->viewers($diary) === null) {
            return; // a private diary has no audience
        }

        $author = $diary->member;
        $friendIds = NotificationKind::DiaryNewPostOnlyFriends->isAvailable() ? $recipients->friendIds($author)->flip() : collect();

        $fanout->run(
            fn () => $recipients->viewers($diary),
            function (EloquentCollection $members) use ($friendIds): Closure {
                $choices = BroadcastChoices::among($members->pluck('id'), [NotificationKind::DiaryNewPost, NotificationKind::DiaryNewPostOnlyFriends]);

                return fn (Member $member): array => $choices->channelsFor(
                    (int) $member->getKey(),
                    $friendIds->has($member->getKey())
                        ? [NotificationKind::DiaryNewPost, NotificationKind::DiaryNewPostOnlyFriends]
                        : [NotificationKind::DiaryNewPost],
                    canMail: $member->email !== null,
                );
            },
            fn (array $channels) => new DiaryPostedNotification($diary, $author, $channels),
        );
    }
}
