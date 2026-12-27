<?php

declare(strict_types=1);

namespace App\Features\Friend;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Support\Feature;

/** Where the viewer and a member stand with each other: `friend`, `sent`, `received` or `none`. */
final class FriendStatus
{
    /**
     * Null where there is nothing to say or to ask: of oneself, with the unit off, or with a block either way, as the form
     * of a friend request refuses both directions.
     */
    public static function between(?Member $viewer, Member $member): ?string
    {
        if (! Feature::Friend->enabled() || $viewer === null || $viewer->is($member) || BlockLookup::hasAnyBlockBetween($viewer, $member)) {
            return null;
        }

        return match (true) {
            $viewer->isFriendsWith($member) => 'friend',
            $member->hasPendingRequestFrom($viewer) => 'sent',
            $viewer->hasPendingRequestFrom($member) => 'received',
            // Nothing signs in as an AI account to answer a request, so none is offered.
            $member->isAiAccount() => null,
            default => 'none',
        };
    }
}
