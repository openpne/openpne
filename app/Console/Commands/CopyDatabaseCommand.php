<?php

namespace App\Console\Commands;

use App\Database\DatabaseServerProbe;
use App\Database\InstantColumns;
use App\Database\SQLiteSchemaBuilder;
use App\Database\TimesToUtc;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Pdo\Mysql;
use PDOException;

/**
 * See docs/changing-database-engine.md, "Copying the database".
 */
class CopyDatabaseCommand extends Command
{
    use ConfirmableTrait;

    /** SQLite's SQLITE_MAX_VARIABLE_NUMBER was 999 before 3.32, and this stays under it rather than probe. */
    private const PLACEHOLDER_BUDGET = 900;

    /**
     * One INSERT goes to a server as one packet, and MariaDB refuses one over 16 MB by default. A row
     * larger than this goes alone.
     */
    private const BATCH_BYTES = 1024 * 1024;

    private const DRIVERS = ['sqlite', 'mysql', 'mariadb'];

    /** Filled by their migration, so a new target holds rows here before anyone used it: the source's replace them. */
    private const SEEDED = ['site_reactions', 'stored_time_conversions'];

    protected $signature = 'openpne:copy-database
        {--from= : Source connection (default: the app\'s own)}
        {--to= : Target connection}
        {--from-database= : Override the source connection\'s database name / SQLite path}
        {--to-database= : Override the target connection\'s database name / SQLite path}
        {--chunk=500 : Rows per INSERT at most}
        {--force : Skip the production confirmation}';

    protected $description = 'Copy this site\'s database onto another connection (SQLite, MySQL, MariaDB)';

    public function handle(DatabaseServerProbe $servers): int
    {
        $from = (string) ($this->option('from') ?: config('database.default'));
        $to = (string) ($this->option('to') ?? '');

        if ($to === '') {
            $this->error('--to is required: the connection to copy into.');

            return self::FAILURE;
        }

        foreach ([$from, $to] as $name) {
            if (config("database.connections.{$name}") === null) {
                $this->error("Unknown database connection [{$name}].");

                return self::FAILURE;
            }

            $this->resolveUrl($name);

            $driver = (string) config("database.connections.{$name}.driver");

            if (! in_array($driver, self::DRIVERS, true)) {
                $this->error("[{$name}] uses the [{$driver}] driver; only SQLite, MySQL and MariaDB are supported.");

                return self::FAILURE;
            }
        }

        $this->overrideDatabase($from, $this->option('from-database'));
        $this->overrideDatabase($to, $this->option('to-database'));

        if ($this->sameDatabase($from, $to)) {
            $this->error("[{$from}] and [{$to}] resolve to the same database.");

            return self::FAILURE;
        }

        foreach ([$from, $to] as $name) {
            $server = $servers->behind($name);
            if ($server !== null && $server->driver() !== DB::connection($name)->getDriverName()) {
                $this->error("[{$name}] is {$server->name()}, which needs a connection of the [{$server->driver()}] driver.");

                return self::FAILURE;
            }
            // A site may move off a server below the floor, as long as its own settings still open it.
            if ($server?->supported() === false && ($name === $to || ! $this->opens($name))) {
                $this->error("[{$name}] is {$server->name()}, and OpenPNE runs on {$server->minimum()} or later only.");

                return self::FAILURE;
            }
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        if (! Schema::connection($from)->hasTable('migrations')) {
            $this->error("[{$from}] has no migrations table — it is not a database this command copies (an OpenPNE 3 site moves by docs/upgrading-from-openpne3.md).");

            return self::FAILURE;
        }

        $unfinished = new TimesToUtc(DB::connection($from), InstantColumns::TABLES)->unfinished();
        if ($unfinished !== null) {
            $this->error("Some of the times in [{$from}] are in UTC and some are not. Finish `php artisan {$unfinished}` there first.");

            return self::FAILURE;
        }

        if (! $this->prepareTarget($from, $to)) {
            return self::FAILURE;
        }

        if (! $this->requireMatchingTables($from, $to) || ! $this->requireEmptyTarget($to)) {
            return self::FAILURE;
        }

        $plans = $this->plan($from, $to, $this->tablesToCopy($from, $to));

        $marks = $plans === null ? null : $this->highWaterMarks($from, array_keys($plans));

        if ($plans === null || $marks === null) {
            return self::FAILURE;
        }

        $this->copy($from, $to, $plans, $marks);

        return $this->verify($from, $to, array_keys($plans)) ? self::SUCCESS : self::FAILURE;
    }

    private function opens(string $connection): bool
    {
        try {
            DB::connection($connection)->getPdo();
        } catch (PDOException) {
            return false;
        }

        return true;
    }

    /**
     * Every connection reads the one DB_URL, whose driver, host and database win over the connection's own
     * when it opens. It belongs to the site's connection and to one of its kind; any other would open the
     * site's database under its own name.
     */
    private function resolveUrl(string $connection): void
    {
        $config = config("database.connections.{$connection}");

        if (blank($config['url'] ?? null)) {
            return;
        }

        $resolved = (new ConfigurationUrlParser)->parseConfiguration($config);
        $itsOwn = $connection === config('database.default') || $resolved['driver'] === $config['driver'];

        config(["database.connections.{$connection}" => $itsOwn ? $resolved : [...$config, 'url' => null]]);
        DB::purge($connection);
    }

    private function overrideDatabase(string $connection, mixed $database): void
    {
        if ($database === null || $database === '') {
            return;
        }

        config(["database.connections.{$connection}.database" => (string) $database]);
        DB::purge($connection);
    }

    private function sameDatabase(string $a, string $b): bool
    {
        $address = fn (string $name) => array_map(
            fn (string $key) => config("database.connections.{$name}.{$key}"),
            ['driver', 'host', 'port', 'database'],
        );

        return $address($a) === $address($b);
    }

    private function prepareTarget(string $from, string $to): bool
    {
        if (! Schema::connection($to)->hasTable('migrations')) {
            $this->line("Creating the schema on [{$to}].");

            if ($this->call('migrate', ['--database' => $to, '--force' => true]) !== self::SUCCESS) {
                return false;
            }
        }

        $missing = array_diff($this->migrationNames($from), $this->migrationNames($to));
        $extra = array_diff($this->migrationNames($to), $this->migrationNames($from));

        if ($missing === [] && $extra === []) {
            return true;
        }

        $this->error("[{$to}] is at a different schema version than [{$from}].");

        foreach ($missing as $migration) {
            $this->line("  only on {$from}: {$migration}");
        }

        foreach ($extra as $migration) {
            $this->line("  only on {$to}: {$migration}");
        }

        return false;
    }

    /**
     * Every read here decides something about the copy, so all of them are pinned to the write
     * connection rather than a replica that lags the database being copied.
     */
    private function authoritative(Connection $connection, string $table): QueryBuilder
    {
        return $connection->table($table)->useWritePdo();
    }

    /** @return list<string> */
    private function migrationNames(string $connection): array
    {
        return $this->authoritative(DB::connection($connection), 'migrations')
            ->orderBy('migration')->pluck('migration')->all();
    }

    /**
     * `migrations` is excluded: the target wrote its own when it migrated, and that record — not the
     * source's — describes the schema the rows land in.
     *
     * @return list<string>
     */
    private function tablesToCopy(string $from, string $to): array
    {
        $tables = array_intersect($this->tableNames($from), $this->tableNames($to));

        return array_values(array_diff($tables, ['migrations']));
    }

    /** @return list<string> */
    private function tableNames(string $connection): array
    {
        $schema = Schema::connection($connection);
        // Unscoped, MySQL lists every database the user can see, not only this connection's.
        $tables = $schema->getTableListing($schema->getCurrentSchemaListing(), schemaQualified: false);
        sort($tables);

        return $tables;
    }

    /**
     * The source may hold extra tables — after an OpenPNE 3 upgrade the restored OpenPNE 3 ones —
     * which are named rather than silently left out.
     */
    private function requireMatchingTables(string $from, string $to): bool
    {
        $sourceOnly = array_diff($this->tableNames($from), $this->tableNames($to));
        $targetOnly = array_diff($this->tableNames($to), $this->tableNames($from));

        if ($sourceOnly !== []) {
            $this->warn(count($sourceOnly).' table(s) exist only on ['.$from.'] and are not OpenPNE\'s own (tables of OpenPNE 3 stay after its upgrade) — not copied:');

            foreach ($sourceOnly as $table) {
                $this->line("  {$table}");
            }
        }

        if ($targetOnly === []) {
            return true;
        }

        $this->error("[{$to}] defines table(s) [{$from}] does not have: ".implode(', ', $targetOnly));

        return false;
    }

    /**
     * Every target table, not only the ones about to be written: a table the copy never touches still
     * ends up in the result, and the result is meant to be the source and nothing else.
     */
    private function requireEmptyTarget(string $to): bool
    {
        $occupied = array_values(array_filter(
            array_diff($this->tableNames($to), ['migrations', ...self::SEEDED]),
            fn (string $table) => $this->authoritative(DB::connection($to), $table)->exists(),
        ));

        if ($occupied === []) {
            return true;
        }

        $this->error("[{$to}] already holds rows — copy into an empty database so the result is the source and nothing else.");

        foreach ($occupied as $table) {
            $this->line("  {$table}");
        }

        return false;
    }

    /**
     * Resolve each table's columns before anything is written, so a schema the copy cannot represent
     * faithfully aborts while the target is still empty.
     *
     * @param  list<string>  $tables
     * @return array<string, array{columns: list<string>, binary: array<string, true>, dates: array<string, true>, batch: int}>|null
     */
    private function plan(string $from, string $to, array $tables): ?array
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $sqliteTarget = DB::connection($to)->getDriverName() === 'sqlite';
        $plans = [];

        foreach ($tables as $table) {
            $columns = Schema::connection($from)->getColumns($table);
            $names = array_column($columns, 'name');
            $targetNames = array_column(Schema::connection($to)->getColumns($table), 'name');

            // Drift on a hand-altered site: a source-only column would be dropped and a target-only one
            // filled with a default the source never held.
            $sourceOnly = array_diff($names, $targetNames);
            $targetOnly = array_diff($targetNames, $names);

            if ($sourceOnly !== [] || $targetOnly !== []) {
                $this->error("{$table} does not have the same columns on both sides.");

                foreach (['only on '.$from => $sourceOnly, 'only on '.$to => $targetOnly] as $side => $missing) {
                    $missing === [] || $this->line("  {$side}: ".implode(', ', $missing));
                }

                $this->line('  Reconcile them on a copy of the source, or extend the schema on both sides, then run this again.');

                return null;
            }

            $binary = array_column(array_filter($columns, $this->isBinary(...)), 'name');
            $dates = $sqliteTarget ? array_column(array_filter($columns, fn (array $column) => $column['type_name'] === 'date'), 'name') : [];

            $plans[$table] = [
                'columns' => array_values($names),
                'binary' => array_fill_keys($binary, true),
                'dates' => array_fill_keys($dates, true),
                'batch' => $this->batchRows($chunk, count($names)),
            ];
        }

        return $plans;
    }

    private function batchRows(int $chunk, int $columns): int
    {
        return max(1, min($chunk, intdiv(self::PLACEHOLDER_BUDGET, max(1, $columns))));
    }

    /** @param  array{type_name: string}  $column */
    private function isBinary(array $column): bool
    {
        return str_contains($column['type_name'], 'blob') || str_contains($column['type_name'], 'binary');
    }

    /**
     * Read before any cursor opens: an unbuffered MySQL or MariaDB source runs no other query while one is open.
     *
     * @param  list<string>  $tables
     * @return array<string, int>|null the highest id each table has handed out, deleted rows included
     */
    private function highWaterMarks(string $from, array $tables): ?array
    {
        $source = DB::connection($from);
        $sqlite = $source->getDriverName() === 'sqlite';
        $sequences = $sqlite ? $this->sqliteSequences($source) : [];
        $marks = [];

        foreach ($tables as $table) {
            $counter = $sqlite ? ($sequences[$table] ?? null) : $this->mysqlAutoIncrement($source, $table);

            if ($counter === null) {
                continue;
            }

            $value = filter_var($counter, FILTER_VALIDATE_INT);

            if ($value === false || $value >= PHP_INT_MAX) {
                $this->error("{$table}'s id counter [{$counter}] does not fit a signed 64-bit integer.");

                return null;
            }

            // sqlite_sequence holds the last id handed out, AUTO_INCREMENT the next one.
            $mark = $sqlite ? $value : $value - 1;

            if ($mark > 0) {
                $marks[$table] = $mark;
            }
        }

        return $marks;
    }

    /** @return array<string, string> */
    private function sqliteSequences(Connection $source): array
    {
        $exists = $source->selectOne("select 1 from sqlite_master where type = 'table' and name = 'sqlite_sequence'", [], false);

        if ($exists === null) {
            return [];
        }

        return collect($source->select('select name, seq from sqlite_sequence', [], false))
            ->mapWithKeys(fn (object $row) => [$row->name => (string) $row->seq])
            ->all();
    }

    /** information_schema is not read: its AUTO_INCREMENT is a statistics cache that can be stale or NULL. */
    private function mysqlAutoIncrement(Connection $source, string $table): ?string
    {
        $row = $source->selectOne('show create table '.$source->getQueryGrammar()->wrapTable($table), [], false);

        return self::autoIncrementOption((string) ((array) $row)['Create Table']);
    }

    /** The table options follow the line that closes the column list, since a column's comment or default can spell the option too. */
    public static function autoIncrementOption(string $createTable): ?string
    {
        if (preg_match('/^\)(.*)$/m', $createTable, $options) !== 1) {
            return null;
        }

        $unquoted = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", "''", $options[1]);

        return preg_match('/(?:^|\s)AUTO_INCREMENT=(\d+)(?:\s|$)/', (string) $unquoted, $match) === 1 ? $match[1] : null;
    }

    /**
     * @param  array<string, array{columns: list<string>, binary: array<string, true>, dates: array<string, true>, batch: int}>  $plans
     * @param  array<string, int>  $marks
     */
    private function copy(string $from, string $to, array $plans, array $marks): void
    {
        $source = DB::connection($from);
        $target = DB::connection($to);
        $sqliteTarget = $target->getDriverName() === 'sqlite';

        $this->line('Copying '.count($plans).' table(s) into ['.$to.'].');

        if (! $sqliteTarget) {
            $this->raiseAutoIncrements($to, $marks);
        }

        $restore = $this->streamSource($source);

        try {
            // The PRAGMA a SQLite target needs is a no-op inside a transaction, so constraints go down
            // first and the transaction opens within that.
            Schema::connection($to)->withoutForeignKeyConstraints(function () use ($source, $target, $plans, $marks, $sqliteTarget) {
                $target->transaction(function () use ($source, $target, $plans, $marks, $sqliteTarget) {
                    foreach (array_intersect(self::SEEDED, array_keys($plans)) as $table) {
                        $target->table($table)->delete();
                    }

                    foreach ($plans as $table => $plan) {
                        $rows = $this->copyTable($source, $target, $table, $plan);
                        $this->line(sprintf('  %-44s %10s rows', $table, number_format($rows)));
                    }

                    if ($sqliteTarget) {
                        $this->raiseSqliteSequences($target, $marks);
                    }
                });
            });
        } finally {
            $restore();
        }
    }

    /**
     * ALTER TABLE commits implicitly, so this runs before the copy's transaction, and a failed copy leaves the counters raised on tables still empty.
     *
     * @param  array<string, int>  $marks
     */
    private function raiseAutoIncrements(string $to, array $marks): void
    {
        $target = DB::connection($to);

        foreach ($marks as $table => $mark) {
            if (! in_array(true, array_column(Schema::connection($to)->getColumns($table), 'auto_increment'), true)) {
                continue;
            }

            $target->statement('alter table '.$target->getQueryGrammar()->wrapTable($table).' auto_increment = '.($mark + 1));
        }
    }

    /**
     * The copied rows have already raised each sequence to their highest id, which a deleted row's id can exceed.
     *
     * @param  array<string, int>  $marks
     */
    private function raiseSqliteSequences(Connection $target, array $marks): void
    {
        foreach ($marks as $table => $mark) {
            $sql = $target->scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);

            if (! is_string($sql) || ! SQLiteSchemaBuilder::autoIncrements($sql)) {
                continue;
            }

            $current = $target->scalar('select seq from sqlite_sequence where name = ?', [$table]);

            if ($current !== null && (int) $current >= $mark) {
                continue;
            }

            // sqlite_sequence has no unique key on name, so no upsert.
            $target->delete('delete from sqlite_sequence where name = ?', [$table]);
            $target->insert('insert into sqlite_sequence (name, seq) values (?, ?)', [$table, $mark]);
        }
    }

    /**
     * A buffered MySQL or MariaDB result holds the whole table in PHP memory before the first row is read, which
     * file_bin alone can outgrow. It is the write PDO that is unbuffered, that being the one the
     * reads are pinned to.
     *
     * @return callable(): void puts the attribute back the way it was found
     */
    private function streamSource(Connection $source): callable
    {
        if ($source->getDriverName() === 'sqlite') {
            return static fn () => null;
        }

        $attribute = Mysql::ATTR_USE_BUFFERED_QUERY;

        $pdo = $source->getPdo();
        $buffered = $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, false);

        return static fn () => $pdo->setAttribute($attribute, $buffered);
    }

    /** @param  array{columns: list<string>, binary: array<string, true>, dates: array<string, true>, batch: int}  $plan */
    private function copyTable(Connection $source, Connection $target, string $table, array $plan): int
    {
        $grammar = $target->getQueryGrammar();
        $sql = 'insert into '.$grammar->wrapTable($table)
            .' ('.implode(', ', array_map($grammar->wrap(...), $plan['columns'])).') values ';
        $row = '('.implode(', ', array_fill(0, count($plan['columns']), '?')).')';

        $written = 0;
        $batch = [];
        $bytes = 0;

        foreach ($this->authoritative($source, $table)->cursor() as $record) {
            $record = (array) $record;
            $size = array_sum(array_map(fn (mixed $value) => strlen((string) $value), $record));

            if ($batch !== [] && $bytes + $size > self::BATCH_BYTES) {
                $written += $this->insertBatch($target, $sql, $row, $plan, $batch);
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $record;
            $bytes += $size;

            // Written before the next row is fetched, so that two large files are not in memory at once.
            if (count($batch) >= $plan['batch'] || $bytes >= self::BATCH_BYTES) {
                $written += $this->insertBatch($target, $sql, $row, $plan, $batch);
                $batch = [];
                $bytes = 0;
            }
        }

        return $written + ($batch === [] ? 0 : $this->insertBatch($target, $sql, $row, $plan, $batch));
    }

    /**
     * @param  array{columns: list<string>, binary: array<string, true>, dates: array<string, true>, batch: int}  $plan
     * @param  list<array<string, mixed>>  $batch
     */
    private function insertBatch(Connection $target, string $sql, string $row, array $plan, array $batch): int
    {
        $statement = $target->getPdo()->prepare($sql.implode(', ', array_fill(0, count($batch), $row)));
        $position = 1;

        foreach ($batch as $record) {
            foreach ($plan['columns'] as $column) {
                $value = $record[$column] ?? null;

                match (true) {
                    $value === null => $statement->bindValue($position, null, PDO::PARAM_NULL),
                    // PARAM_STR can corrupt binary data on any of the drivers (text binding, emulated-prepare
                    // quoting) — the reason App\Files\DbBlobFileStorage binds file_bin.bin as a LOB too.
                    isset($plan['binary'][$column]) => $statement->bindValue($position, $value, PDO::PARAM_LOB),
                    is_int($value), is_bool($value) => $statement->bindValue($position, (int) $value, PDO::PARAM_INT),
                    isset($plan['dates'][$column]) => $statement->bindValue($position, self::sqliteDate((string) $value), PDO::PARAM_STR),
                    default => $statement->bindValue($position, (string) $value, PDO::PARAM_STR),
                };

                $position++;
            }
        }

        $statement->execute();

        return count($batch);
    }

    /**
     * SQLite keeps a date as the string it is given, and Eloquent's date cast gives it the grammar's
     * `Y-m-d H:i:s`, so a server's `Y-m-d` copied as-is would compare below the same day written later.
     */
    private static function sqliteDate(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value.' 00:00:00' : $value;
    }

    /** @param  list<string>  $tables */
    private function verify(string $from, string $to, array $tables): bool
    {
        $mismatched = [];

        foreach ($tables as $table) {
            $expected = $this->authoritative(DB::connection($from), $table)->count();
            $actual = $this->authoritative(DB::connection($to), $table)->count();

            if ($expected !== $actual) {
                $mismatched[] = "  {$table}: {$from} has {$expected}, {$to} has {$actual}";
            }
        }

        if ($mismatched !== []) {
            $this->error('Row counts do not match after the copy:');
            $this->line(implode(PHP_EOL, $mismatched));

            return false;
        }

        $this->info(count($tables).' table(s) copied, row counts match.');

        return true;
    }
}
