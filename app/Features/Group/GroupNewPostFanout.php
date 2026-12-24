<?php

namespace App\Features\Group;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Notifications\BroadcastFanout;
use App\Notifications\Settings\BroadcastChoices;
use App\Notifications\Settings\NotificationKind;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\Notification;

/** See docs/internals/notifications.md, "Broadcast fan-out". */
class GroupNewPostFanout
{
    public function __construct(private readonly BroadcastFanout $fanout) {}

    /**
     * @param  Closure(): Builder<Member>  $audience  the members to reach, already excluding the actor and anyone the caller notified inline
     * @param  Member|null  $author  whose blocks keep a member out, for the chunks to come even when made while this runs; null where a block does not count
     * @param  bool  $mailTemplateEnabled  the mail template's admin toggle, resolved once by the caller
     * @param  Closure(list<string>): Notification  $makeNotification
     */
    public function run(Closure $audience, ?Member $author, NotificationKind $kind, bool $mailTemplateEnabled, Closure $makeNotification): void
    {
        $this->fanout->run(
            $audience,
            function (EloquentCollection $members) use ($author, $kind, $mailTemplateEnabled): Closure {
                $blocked = $author === null ? [] : array_flip(BlockLookup::idsBlockedBetween($author));
                $choices = BroadcastChoices::among($members->pluck('id'), [$kind]);

                return fn (Member $member): array => isset($blocked[$member->getKey()])
                    ? []
                    : $choices->channelsFor((int) $member->getKey(), [$kind], canMail: $mailTemplateEnabled && $member->email !== null);
            },
            $makeNotification,
        );
    }
}
