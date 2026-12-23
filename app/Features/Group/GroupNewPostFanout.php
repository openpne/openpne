<?php

namespace App\Features\Group;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
                $optedOut = $this->optedOut($kind, $members->pluck('id'));

                foreach ($members as $member) {
                    $wants = fn (string $channel): bool => ! isset($optedOut[$channel][(int) $member->getKey()]);

                    $channels = [];
                    // A login-impossible member (no address) still gets the in-app feed row, but no mail.
                    if ($mailTemplateEnabled && $member->email !== null && $wants('mail')) {
                        $channels[] = 'mail';
                    }
                    if ($wants('web')) {
                        $channels[] = 'database';
                    }
                    if ($channels === []) {
                        continue;
                    }

                    $member->notify(
                        $makeNotification($channels)->locale($member->locale ?? (string) config('app.locale')),
                    );
                }
            });
    }

    /**
     * Everyone absent from the result defaults to on.
     *
     * @param  Collection<int, int>  $ids
     * @return array<string, array<int, true>>
     */
    private function optedOut(NotificationKind $kind, Collection $ids): array
    {
        $out = [];

        DB::table('member_notification_settings')
            ->where('kind', $kind->value)
            ->where('is_enabled', false)
            ->whereIntegerInRaw('member_id', $ids)
            ->get(['member_id', 'channel'])
            ->each(function (object $row) use (&$out): void {
                $out[$row->channel][(int) $row->member_id] = true;
            });

        return $out;
    }
}
