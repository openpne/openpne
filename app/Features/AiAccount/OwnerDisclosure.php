<?php

declare(strict_types=1);

namespace App\Features\AiAccount;

use App\Features\Profile\ProfileAccess;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Whose AI account a profile says it is (docs/internals/member-profile.md, "The owner of an AI account"). */
final class OwnerDisclosure
{
    /** The `sns_settings` row the migration that announced it wrote; a site without one shows owners at once. */
    public const SHOWN_FROM_KEY = 'ai_owner_shown_from';

    /** Both the `type` and the `data.kind` of the notification rows that migration wrote. */
    public const NOTIFICATION = 'ai_owner_shown';

    /**
     * Null for a person's profile and until the announced day. A guest is told only an owner whose
     * own page a guest may open; a block between the viewer and the owner changes nothing.
     */
    public static function ownerFor(?Member $viewer, Member $subject): ?Member
    {
        if (! $subject->isAiAccount() || self::pendingFrom() !== null) {
            return null;
        }

        $owner = $subject->owner;

        return $viewer !== null || ProfileAccess::isWebPublic($owner) ? $owner : null;
    }

    /** The day owners start to show, in the site's zone, while it is still ahead. */
    public static function pendingFrom(): ?CarbonImmutable
    {
        $stored = DB::table('sns_settings')->where('key', self::SHOWN_FROM_KEY)->value('value');
        if ($stored === null) {
            return null;
        }

        $from = self::day((string) $stored);

        return $from->isFuture() ? $from : null;
    }

    public static function day(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored)->setTimezone(date_default_timezone_get());
    }
}
