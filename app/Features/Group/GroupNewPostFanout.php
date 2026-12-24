<?php

namespace App\Features\Group;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Notifications\Settings\BroadcastChoices;
use App\Notifications\Settings\NotificationKind;
use App\Queue\JobTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\Notification;

/** See docs/internals/notifications.md, "Broadcast fan-out". */
class GroupNewPostFanout
{
    public function __construct(private readonly int $chunk = 1000) {}

    /**
     * @param  Builder<Member>  $audience  the members to reach, already excluding the actor and anyone the caller notified inline
     * @param  Member|null  $author  whose blocks keep a member out, for the chunks to come even when made while this runs; null where a block does not count
     * @param  bool  $mailTemplateEnabled  the mail template's admin toggle, resolved once by the caller
     * @param  callable(list<string>): Notification  $makeNotification
     */
    public function run(Builder $audience, ?Member $author, NotificationKind $kind, bool $mailTemplateEnabled, callable $makeNotification): void
    {
        $audience
            ->select('id', 'email', 'locale', 'owner_member_id')
            ->chunkById($this->chunk, function (EloquentCollection $members) use ($author, $kind, $mailTemplateEnabled, $makeNotification): void {
                if ($author !== null) {
                    $members = $members->except(BlockLookup::idsBlockedBetween($author));
                }
                $choices = BroadcastChoices::among($members->pluck('id'), [$kind]);

                JobTable::commitTogether(function () use ($members, $choices, $kind, $mailTemplateEnabled, $makeNotification): void {
                    foreach ($members as $member) {
                        $channels = $choices->channelsFor((int) $member->getKey(), [$kind], canMail: $mailTemplateEnabled && $member->email !== null);
                        if ($channels === []) {
                            continue;
                        }

                        $member->notify(
                            $makeNotification($channels)->locale($member->locale ?? (string) config('app.locale')),
                        );
                    }
                });
            });
    }
}
