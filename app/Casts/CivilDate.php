<?php

declare(strict_types=1);

namespace App\Casts;

use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A day on the calendar with no instant behind it, such as a birthday or the day of an event: stored as
 * written, never converted between time zones, and handed out as that day's midnight on the site's clock.
 * A query compares such a column with a string ({@see self::format()}): a DateTime bound to a query is an
 * instant and moves to UTC on its way.
 *
 * @implements CastsAttributes<Carbon, DateTimeInterface|string>
 */
final class CivilDate implements CastsAttributes
{
    /** The date handed out is mutable, so a caller's addDay() must not reach the next reader or the row. */
    public bool $withoutObjectCaching = true;

    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value)->startOfDay();
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::format($value instanceof DateTimeInterface ? $value : Carbon::parse($value));
    }

    /** @param  string|null  $firstValue */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return $this->get($model, $key, $firstValue, [])?->toDateString() === $this->get($model, $key, $secondValue, [])?->toDateString();
    }

    /** The day a request names as `Y-m-d`, or null for anything else: one the calendar does not have, or of a year nothing here is dated in. */
    public static function named(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A((?:19|20|21)\d{2})-(\d{2})-(\d{2})\z/', $value, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1])
            ? $value
            : null;
    }

    /** What a DATETIME column holds for the day a date reads as in its own zone. */
    public static function format(DateTimeInterface $day): string
    {
        return $day->format('Y-m-d 00:00:00');
    }
}
