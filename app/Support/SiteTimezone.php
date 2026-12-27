<?php

namespace App\Support;

use App\Database\StoredTime;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The site's clock, as configured by APP_TIMEZONE: every time is shown and typed in it, for every member
 * (docs/internals/runtime.md, "Site timezone"). What the database holds is {@see StoredTime}'s.
 */
final class SiteTimezone
{
    /**
     * LoadConfiguration's date_default_timezone_set only warns on a name it cannot use and keeps the
     * previous zone, so a bad APP_TIMEZONE would pass silently. The canonical group only: `ALL_WITH_BC`
     * carries tzdata filenames that the client's Intl rejects and that corrupt date_default_timezone_get.
     *
     * @throws InvalidArgumentException
     */
    public static function assertUsable(string $timezone, string $setting = 'APP_TIMEZONE'): void
    {
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException("{$setting} [{$timezone}] is not a canonical IANA timezone name.");
        }
    }
}
