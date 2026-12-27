<?php

declare(strict_types=1);

namespace App\Database;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The one place that knows a DATETIME column holds UTC while PHP runs on the site's clock
 * (docs/internals/runtime.md, "Site timezone"). A model and a bound DateTime go through it by
 * themselves; a time read or written as a string by a query builder has to be passed here by hand.
 */
final class StoredTime
{
    public const UTC = 'UTC';

    private const FORMAT = 'Y-m-d H:i:s';

    private static ?string $zone = null;

    /** The zone the database's strings are in. */
    public static function zone(): string
    {
        return self::$zone ?? self::UTC;
    }

    /**
     * For a migration that ran before the times moved to UTC, which reads and writes them as they were, on
     * the site's clock. Only `migrate` sets this, until the migration that moves them has run; null is UTC.
     */
    public static function inZone(?string $zone): void
    {
        self::$zone = $zone;
    }

    /** A string a query read from the database, as an instant on the site's clock. */
    public static function parse(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored, self::zone())->setTimezone(date_default_timezone_get());
    }

    /** The string the database holds for an instant. */
    public static function format(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::zone())->format(self::FORMAT);
    }
}
