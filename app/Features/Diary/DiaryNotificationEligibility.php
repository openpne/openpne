<?php

namespace App\Features\Diary;

use App\Features\Block\BlockLookup;
use App\Models\Diary;
use App\Models\Member;

/**
 * Who a diary or a comment on one may be announced to, asked again in each notification's
 * `shouldSend()` (docs/internals/notifications.md, "Delivery-time re-checks").
 */
final class DiaryNotificationEligibility
{
    public static function canReceive(Member $recipient, Diary $diary, Member $actor): bool
    {
        return ! $recipient->is_login_rejected
            && DiaryAccess::canView($recipient, $diary)
            && ! BlockLookup::hasAnyBlockBetween($recipient, $actor);
    }
}
