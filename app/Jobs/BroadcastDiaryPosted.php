<?php

namespace App\Jobs;

use App\Features\Diary\Queries\DiaryPostedRecipients;
use App\Models\Diary;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\Settings\BroadcastChoices;
use App\Notifications\Settings\NotificationKind;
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
class BroadcastDiaryPosted implements Broadcast, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const CHUNK = 1000;

    public function __construct(public readonly int $diaryId) {}

    public function handle(DiaryPostedRecipients $recipients): void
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

        $audience = $recipients->viewers($diary);
        if ($audience === null) {
            return; // a private diary has no audience
        }

        $author = $diary->member;
        $friendIds = NotificationKind::DiaryNewPostOnlyFriends->isAvailable() ? $recipients->friendIds($author)->flip() : collect();

        $audience->select('id', 'email', 'locale', 'owner_member_id')
            ->chunkById(self::CHUNK, function (EloquentCollection $members) use ($diary, $author, $friendIds): void {
                $choices = BroadcastChoices::among($members->pluck('id'), [NotificationKind::DiaryNewPost, NotificationKind::DiaryNewPostOnlyFriends]);

                JobTable::commitTogether(function () use ($members, $choices, $diary, $author, $friendIds): void {
                    foreach ($members as $member) {
                        $kinds = $friendIds->has($member->getKey())
                            ? [NotificationKind::DiaryNewPost, NotificationKind::DiaryNewPostOnlyFriends]
                            : [NotificationKind::DiaryNewPost];
                        $channels = $choices->channelsFor((int) $member->getKey(), $kinds, canMail: $member->email !== null);
                        if ($channels === []) {
                            continue;
                        }

                        $member->notify(
                            (new DiaryPostedNotification($diary, $author, $channels))
                                ->locale($member->locale ?? (string) config('app.locale')),
                        );
                    }
                });
            });
    }
}
