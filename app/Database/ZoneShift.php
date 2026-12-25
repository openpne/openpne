<?php

declare(strict_types=1);

namespace App\Database;

use DateTimeImmutable;
use DateTimeZone;

/**
 * SQL that moves a DATETIME column between a zone's wall clock and UTC. The offsets come from PHP and are
 * written into the statement: a MySQL server need not have its time zone tables, and SQLite has none.
 */
final readonly class ZoneShift
{
    /** What a DATETIME holds, a day short of either end so that no zone's offset leaves the range. */
    public const FIRST = '1000-01-02 00:00:00';

    public const LAST = '9999-12-30 00:00:00';

    /** @param  non-empty-list<array{before: ?string, seconds: int}>  $steps  the seconds to add to a value before each bound; the last has none */
    private function __construct(private array $steps) {}

    /**
     * A time the clocks skipped is read as if they had not moved yet, as PHP does, and a repeated one as
     * its first pass, which PHP does for some zones only; nothing tells the passes apart, and either reads
     * the same on the wall. So the old offset holds up to the later of the two walls of the change.
     */
    public static function toUtc(DateTimeZone $zone, string $from, string $to): self
    {
        return self::between($zone, $from, $to, static fn (int $at, int $old, int $new): int => $at + max($old, $new), -1);
    }

    public static function toWall(DateTimeZone $zone, string $from, string $to): self
    {
        return self::between($zone, $from, $to, static fn (int $at): int => $at, 1);
    }

    /** @param  callable(int, int, int): int  $bound  the value, as if UTC, from which the new offset holds */
    private static function between(DateTimeZone $zone, string $from, string $to, callable $bound, int $sign): self
    {
        $utc = new DateTimeZone('UTC');
        $day = 86400;
        $transitions = $zone->getTransitions(
            new DateTimeImmutable(max($from, self::FIRST), $utc)->getTimestamp() - 2 * $day,
            new DateTimeImmutable(min($to, self::LAST), $utc)->getTimestamp() + 2 * $day,
        ) ?: [['offset' => $zone->getOffset(new DateTimeImmutable('now', $utc))]];

        $steps = [];
        for ($i = 1; $i < count($transitions); $i++) {
            [$old, $new] = [$transitions[$i - 1]['offset'], $transitions[$i]['offset']];
            if ($old !== $new) {
                $steps[] = ['before' => gmdate('Y-m-d H:i:s', $bound($transitions[$i]['ts'], $old, $new)), 'seconds' => $sign * $old];
            }
        }
        $steps[] = ['before' => null, 'seconds' => $sign * array_last($transitions)['offset']];

        return new self($steps);
    }

    public function changesNothing(): bool
    {
        return array_all($this->steps, static fn (array $step): bool => $step['seconds'] === 0);
    }

    /** @param  string  $column  already quoted */
    public function sql(string $column, string $driver): string
    {
        $sqlite = $driver === 'sqlite';
        $seconds = static fn (int $seconds): string => $sqlite ? "'{$seconds} seconds'" : (string) $seconds;

        $cases = '';
        foreach ($this->steps as ['before' => $before, 'seconds' => $by]) {
            $cases .= $before === null ? '' : " WHEN {$column} < '{$before}' THEN {$seconds($by)}";
        }
        $last = $seconds(array_last($this->steps)['seconds']);
        $by = $cases === '' ? $last : "CASE{$cases} ELSE {$last} END";
        $moved = $sqlite ? "datetime({$column}, {$by})" : "{$column} + INTERVAL {$by} SECOND";

        // A zero date, whole or in part, stays as it is and so do the ends of the range and what SQLite cannot
        // read as a time: moving it would give NULL, or on MariaDB an error.
        $time = "{$column} BETWEEN '".self::FIRST."' AND '".self::LAST."'".($sqlite ? '' : " AND MONTH({$column}) > 0 AND DAYOFMONTH({$column}) > 0");

        return "CASE WHEN {$time} THEN COALESCE({$moved}, {$column}) ELSE {$column} END";
    }
}
