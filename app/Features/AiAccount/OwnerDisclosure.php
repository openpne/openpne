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
    /** The `sns_settings` row the migration that announced it wrote; a site that ran it without one had no AI accounts, and shows owners at once. */
    public const SHOWN_FROM_KEY = 'ai_owner_shown_from';

    public const MIGRATION = '2026_12_23_000002_announce_that_ai_account_owners_are_shown';

    /** Both the `type` and the `data.kind` of the notification rows that migration wrote. */
    public const NOTIFICATION = 'ai_owner_shown';

    /**
     * Null for a person's profile, until the announced day, and where the migration that announces it
     * has yet to run. A guest is told only an owner whose
     * own page a guest may open. A block is not asked about: the page of the AI account is closed to
     * whoever its owner blocks before this is reached.
     */
    public static function ownerFor(?Member $viewer, Member $subject): ?Member
    {
        if (! $subject->isAiAccount() || ! self::started()) {
            return null;
        }

        $owner = $subject->owner;

        // Gone when the owner's withdrawal ends after $subject was read.
        if ($owner === null) {
            return null;
        }

        return $viewer !== null || ProfileAccess::isWebPublic($owner) ? $owner : null;
    }

    /** The day owners start to show, in the site's zone, while it is still ahead. */
    public static function pendingFrom(): ?CarbonImmutable
    {
        $from = self::shownFrom();

        return $from !== null && $from->isFuture() ? $from : null;
    }

    private static function started(): bool
    {
        // Asked before the day is read: the migration commits the day first and is recorded after, so in
        // the other order one that finishes in between reads as a site that had no AI accounts.
        if (DB::table('migrations')->where('migration', self::MIGRATION)->doesntExist()) {
            return false;
        }

        $from = self::shownFrom();

        return $from === null || ! $from->isFuture();
    }

    private static function shownFrom(): ?CarbonImmutable
    {
        $stored = DB::table('sns_settings')->where('key', self::SHOWN_FROM_KEY)->value('value');

        return $stored === null ? null : self::day((string) $stored);
    }

    public static function day(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored)->setTimezone(date_default_timezone_get());
    }
}
