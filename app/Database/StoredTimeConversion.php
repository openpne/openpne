<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Moves the times of tables from the site's wall clock to UTC, and back.
 *
 * How far each column has come is a row of {@see self::PROGRESS}, written in the transaction of the rows it
 * speaks of. So a run that is cut off goes on where it stopped, a second run finds nothing to do, two at once
 * take turns, and a column noticed later is moved by itself: no time is ever moved twice.
 */
final readonly class StoredTimeConversion
{
    public const PROGRESS = 'stored_time_conversions';

    /** Rows in one transaction: enough for the statement to outweigh its commit, few enough to undo at once. */
    public const ROWS = 20000;

    private const TO_UTC = 'to_utc';

    private const IN_UTC = 'in_utc';

    private const TO_WALL = 'to_wall';

    /** @param  Closure(string, int): void  $told  a table and how many of its rows are done */
    public function __construct(private Connection $db, private DateTimeZone $zone, private ?Closure $told = null, private int $rows = self::ROWS) {}

    /** @param  array<string, list<string>>  $tables  the instants of each; a table or a column the database does not have is passed over */
    public function toUtc(array $tables): void
    {
        $this->makeProgressTable();
        if (self::under($this->db, self::TO_WALL)) {
            throw new RuntimeException('The times are part of the way back from UTC. Finish `php artisan migrate:rollback` first.');
        }

        $this->allowingZeroDates(function () use ($tables): void {
            foreach ($this->present($tables) as $table => $columns) {
                $states = $this->progress($table)->pluck('state', 'column_name');
                $this->move($table, $states->filter(static fn (string $state): bool => $state === self::TO_UTC)->keys()->all(), self::TO_UTC);
                $this->move($table, array_values(array_diff($columns, $states->keys()->all())), self::TO_UTC);
            }
        });
    }

    /** The way back, for every column that was moved, a site's own among them; each goes back to the zone it was read in. */
    public function toWall(): void
    {
        if (! $this->db->getSchemaBuilder()->hasTable(self::PROGRESS)) {
            return;
        }
        if (self::under($this->db, self::TO_UTC)) {
            throw new RuntimeException('The times are part of the way to UTC. Finish `php artisan migrate` first.');
        }

        // All at once and before the first table, so that a way back cut off between two tables shows as one.
        $this->db->table(self::PROGRESS)->where('state', self::IN_UTC)->update(['state' => self::TO_WALL]);

        $this->allowingZeroDates(function (): void {
            foreach ($this->db->table(self::PROGRESS)->useWritePdo()->distinct()->orderBy('table_name')->pluck('table_name') as $table) {
                $marks = $this->progress($table);
                if ($marks->isNotEmpty()) {
                    new self($this->db, new DateTimeZone($marks[0]->zone), $this->told, $this->rows)
                        ->move($table, $marks->pluck('column_name')->all(), self::TO_WALL);
                }
            }
        });
    }

    /** The zone an earlier run read the times in, or null before the first. */
    public static function zoneOf(Connection $db): ?string
    {
        return $db->getSchemaBuilder()->hasTable(self::PROGRESS)
            ? $db->table(self::PROGRESS)->useWritePdo()->value('zone')
            : null;
    }

    /** The command that finishes a move or a way back that was cut off within a table, or null. */
    public static function unfinished(Connection $db): ?string
    {
        return match (true) {
            self::zoneOf($db) === null => null,
            self::under($db, self::TO_WALL) => 'migrate:rollback',
            self::under($db, self::TO_UTC) => 'migrate',
            default => null,
        };
    }

    private static function under(Connection $db, string $state): bool
    {
        return $db->table(self::PROGRESS)->useWritePdo()->where('state', $state)->exists();
    }

    /**
     * @param  array<string, list<string>>  $tables
     * @return array<string, array{from: string, to: string}> by "table.column", of those holding any time
     */
    public function ranges(array $tables): array
    {
        $ranges = [];
        foreach ($this->present($tables) as $table => $columns) {
            foreach ($this->range($table, $columns) as $column => $range) {
                $ranges["{$table}.{$column}"] = $range;
            }
        }

        return $ranges;
    }

    /**
     * A date of zeros, or with zeros in it, stays as it is; but MySQL in strict mode refuses to write one,
     * even where it already stands.
     */
    private function allowingZeroDates(Closure $work): void
    {
        if ($this->db->getDriverName() === 'sqlite') {
            $work();

            return;
        }

        $mode = (string) $this->db->scalar('SELECT @@SESSION.sql_mode', useReadPdo: false);
        $this->db->statement('SET SESSION sql_mode = ?', [
            implode(',', array_diff(explode(',', $mode), ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'TRADITIONAL'])),
        ]);

        try {
            $work();
        } finally {
            $this->db->statement('SET SESSION sql_mode = ?', [$mode]);
        }
    }

    /** @param  list<string>  $columns  all as far as one another */
    private function move(string $table, array $columns, string $state): void
    {
        $columns = $this->present([$table => $columns])[$table] ?? [];
        if ($columns === []) {
            return;
        }

        $assignments = $this->assignments($table, $columns, $state === self::TO_UTC);
        $key = $this->key($table);
        $moved = 0;

        do {
            [$rows, $done] = $this->db->transaction(function () use ($table, $columns, $assignments, $key, $state): array {
                $progress = $this->begun($table, $columns, $state);
                if ($progress === null) {
                    return [0, true];
                }

                $upTo = $assignments === [] || $key === null ? null : $this->bound($table, $key, $progress->after_key);
                $rows = $assignments === [] ? 0 : $this->part($table, $key, $progress->after_key, $upTo)->update($assignments);

                $marks = $this->marks($table, $columns);
                match (true) {
                    $upTo !== null => $marks->update(['after_key' => $upTo]),
                    $state === self::TO_WALL => $marks->delete(),
                    default => $marks->update(['state' => self::IN_UTC, 'after_key' => null]),
                };

                return [$rows, $upTo === null];
            }, attempts: 3);

            $moved += $rows;
            if ($this->told !== null && $rows > 0) {
                ($this->told)($table, $moved);
            }
        } while (! $done);
    }

    /** @param  list<string>  $columns */
    private function marks(string $table, array $columns): Builder
    {
        return $this->db->table(self::PROGRESS)->where('table_name', $table)->whereIn('column_name', $columns);
    }

    /**
     * How far the columns are, locked, on their way to $state; null when another run has finished them meanwhile.
     *
     * @param  list<string>  $columns
     */
    private function begun(string $table, array $columns, string $state): ?object
    {
        if ($state === self::TO_UTC) {
            $this->db->table(self::PROGRESS)->insertOrIgnore(array_map(fn (string $column): array => [
                'table_name' => $table, 'column_name' => $column, 'zone' => $this->zone->getName(), 'state' => $state, 'after_key' => null,
            ], $columns));
        }

        $rows = $this->marks($table, $columns)->orderBy('column_name')->lockForUpdate()->get();
        if ($rows->unique(static fn (object $row): string => "{$row->state} {$row->after_key}")->count() > 1) {
            throw new RuntimeException("Another run is moving other columns of [{$table}]. Run this again when it has finished.");
        }
        $row = $rows->first();
        if ($row === null || $row->state !== $state) {
            return null;
        }
        if ($row->zone !== $this->zone->getName()) {
            throw new RuntimeException("The times of [{$table}] were begun as {$row->zone}, and now they would be read as {$this->zone->getName()}. Set the zone they were begun in.");
        }

        return $row;
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed> column => what it becomes; empty when no value changes
     */
    private function assignments(string $table, array $columns, bool $toUtc): array
    {
        $assignments = [];
        foreach ($this->range($table, $columns) as $column => ['from' => $from, 'to' => $to]) {
            $shift = $toUtc ? ZoneShift::toUtc($this->zone, $from, $to) : ZoneShift::toWall($this->zone, $from, $to);
            if (! $shift->changesNothing()) {
                $assignments[$column] = $this->db->raw($shift->sql($this->db->getQueryGrammar()->wrap($column), $this->db->getDriverName()));
            }
        }

        return $assignments;
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, array{from: string, to: string}>
     */
    private function range(string $table, array $columns): array
    {
        $sqlite = $this->db->getDriverName() === 'sqlite';
        $query = $this->db->table($table)->useWritePdo();
        foreach ($columns as $i => $column) {
            $name = $this->db->getQueryGrammar()->wrap($column);
            $held = 'CASE WHEN '.$name." BETWEEN '".ZoneShift::FIRST."' AND '".ZoneShift::LAST."' THEN ".($sqlite ? "datetime({$name})" : $name).' END';
            $query->selectRaw("MIN({$held}) AS from_{$i}, MAX({$held}) AS to_{$i}");
        }
        $row = $query->first();

        $ranges = [];
        foreach ($columns as $i => $column) {
            if ($row->{"from_{$i}"} !== null) {
                $ranges[$column] = ['from' => (string) $row->{"from_{$i}"}, 'to' => (string) $row->{"to_{$i}"}];
            }
        }

        return $ranges;
    }

    private function part(string $table, ?string $key, ?string $after, ?string $upTo): Builder
    {
        return $this->db->table($table)
            ->when($key !== null && $after !== null, fn (Builder $rows): Builder => $rows->where($key, '>', $after))
            ->when($upTo !== null, fn (Builder $rows): Builder => $rows->where($key, '<=', $upTo));
    }

    /** The key the next part ends at, or null for the rest of the table. */
    private function bound(string $table, string $key, ?string $after): ?string
    {
        $bound = $this->part($table, $key, $after, null)->orderBy($key)->offset($this->rows - 1)->limit(1)->value($key);

        return $bound === null ? null : (string) $bound;
    }

    /** The primary key when it is one column, by which the table is cut; the tables without one are pairs of ids and small rows. */
    private function key(string $table): ?string
    {
        foreach ($this->db->getSchemaBuilder()->getIndexes($table) as $index) {
            if ($index['primary'] && count($index['columns']) === 1) {
                return $index['columns'][0];
            }
        }

        return null;
    }

    /** @return Collection<int, object> a row for each column that has begun */
    private function progress(string $table): Collection
    {
        return $this->db->table(self::PROGRESS)->useWritePdo()->where('table_name', $table)->orderBy('column_name')->get();
    }

    /**
     * @param  array<string, list<string>>  $tables
     * @return array<string, list<string>>
     */
    private function present(array $tables): array
    {
        $schema = $this->db->getSchemaBuilder();
        $present = [];
        foreach ($tables as $table => $columns) {
            $columns = $schema->hasTable($table) ? array_values(array_intersect($columns, $schema->getColumnListing($table))) : [];
            if ($columns !== []) {
                $present[$table] = $columns;
            }
        }

        return $present;
    }

    private function makeProgressTable(): void
    {
        $schema = $this->db->getSchemaBuilder();
        if ($schema->hasTable(self::PROGRESS)) {
            return;
        }

        $schema->create(self::PROGRESS, function (Blueprint $table): void {
            $table->string('table_name', 64);
            $table->string('column_name', 64);
            $table->string('zone', 64);
            $table->string('state', 10);
            $table->string('after_key')->nullable();
            $table->primary(['table_name', 'column_name']);
        });
    }
}
