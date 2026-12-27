<?php

namespace App\Upgrade\Runner;

use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Migrates the OpenPNE 3 `file_bin` BLOBs without rewriting a byte: snapshot, move (RENAME of a
 * prefixed / other-database source), rewire of the file_id FK from `file` onto `files`
 * (docs/internals/upgrade.md, "file_bin"). Idempotent from information_schema state (FK target,
 * source table presence) so a resume or --force-restart re-runs cleanly; MySQL only.
 */
final class FileBinMigration implements Phase
{
    public const VERSION = '1';

    private const SNAPSHOT_KEY = 'file_id_max_snapshot';

    private const MOVE_KEY = 'file_bin_move';

    private const REWIRE_KEY = 'file_bin_rewire';

    private const MISMATCH_SAMPLE = 5;

    /** The move is left out: it is written only off in-place, which the source options decide, so a row, if present, must be completed. */
    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return in_array('files', $targetTables, true) ? [self::SNAPSHOT_KEY, self::REWIRE_KEY] : [];
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public static function optionalKeys(): array
    {
        return [self::MOVE_KEY];
    }

    /**
     * Read-only; returns the errors that abort the run before any write. Call only after
     * SourcePreflight has passed, so the source `file` table is present to COUNT.
     *
     * @return list<string>
     */
    public function preflight(string $sourcePrefix, ?string $sourceDatabase): array
    {
        $fileTable = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'file');
        $fileRows = (int) DB::scalar("SELECT COUNT(*) FROM {$fileTable}");

        // The bytes are in the source file_bin on a fresh run, else in the app's own (in-place, or
        // already moved); an app file_bin absent after a crash mid-move counts as 0.
        $sourcePresent = $this->tableExists($this->sourceSchema($sourceDatabase), $sourcePrefix.'file_bin');
        $binTable = $sourcePresent
            ? InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'file_bin')
            : ($this->appFileBinExists() ? '`file_bin`' : null);
        $bytesRows = $binTable === null ? 0 : (int) DB::scalar("SELECT COUNT(*) FROM {$binTable}");
        $paired = $binTable === null ? 0 : (int) DB::scalar("SELECT COUNT(*) FROM {$fileTable} AS `f` JOIN {$binTable} AS `b` ON `b`.`file_id` = `f`.`id`");

        $errors = [];

        if ($fileRows !== $paired || $bytesRows !== $paired) {
            $error = ($fileRows === $bytesRows
                ? "file and file_bin both have {$fileRows} rows but they do not pair up"
                : "file has {$fileRows} rows but file_bin has {$bytesRows}")
                ." — every file's bytes must be a file_bin row (DB-blob storage; a filesystem-storage site is unsupported).";

            if ($binTable !== null) {
                $error .= self::unpaired($fileTable, 'id', $binTable, 'file_id', $fileRows - $paired)
                    .self::unpaired($binTable, 'file_id', $fileTable, 'id', $bytesRows - $paired);
            }

            $errors[] = $error.match (true) {
                $binTable === null => ' No file_bin table holds the bytes: restore the dump\'s file_bin and re-run.',
                $sourcePresent => ' If the new site was used since an earlier run on these same tables, it changed these rows: start again from a fresh database (stages 1 and 2 of docs/upgrading-from-openpne3.md) instead of deleting any. Otherwise restore a complete dump (one cut short inside file_bin looks like this), or delete the unpaired rows in the source and re-run.',
                default => ' The source has no file_bin, so this database\'s file_bin was checked: an earlier run moves the bytes there, and the new site adds and deletes files in it. Start again from a fresh database (stages 1 and 2 of docs/upgrading-from-openpne3.md), with a dump that includes file_bin, instead of deleting rows.',
            };
        }

        if (! $this->inPlace($sourcePrefix, $sourceDatabase) && $sourcePresent && $this->appFileBinCount() > 0) {
            $errors[] = 'the app file_bin already has rows — refusing to drop it to move the source file_bin in; --force-restart leaves file_bin alone, so start again from a fresh database (stages 1 and 2 of docs/upgrading-from-openpne3.md).';
        }

        // The bytes table becomes the app's own under the app's strict mode, so a zero date in it is
        // refused here although the metadata-only rewire below would not trip on it.
        if ($binTable !== null) {
            array_push($errors, ...$this->zeroDates($binTable));
        }

        return $errors;
    }

    /** @return list<string> */
    private function zeroDates(string $binTable): array
    {
        $counts = DB::selectOne('SELECT '.implode(', ', array_map(
            static fn (string $column): string => 'SUM(CASE WHEN '.ZeroDatePreflight::zeroPredicate("`{$column}`")." THEN 1 ELSE 0 END) AS `{$column}`",
            ['created_at', 'updated_at'],
        ))." FROM {$binTable}");

        $errors = [];
        foreach (['created_at', 'updated_at'] as $column) {
            $rows = (int) $counts->{$column};
            if ($rows === 0) {
                continue;
            }
            $zero = ZeroDatePreflight::zeroPredicate("`{$column}`");
            $ids = array_map(
                static fn (object $row): int => (int) $row->file_id,
                DB::select("SELECT `file_id` FROM {$binTable} WHERE {$zero} ORDER BY `file_id` LIMIT ".self::MISMATCH_SAMPLE),
            );
            $errors[] = self::zeroDateMessage($binTable, $column, $rows, $ids);
        }

        return $errors;
    }

    /** @param  list<int>  $fileIds */
    public static function zeroDateMessage(string $binTable, string $column, int $rows, array $fileIds): string
    {
        return "{$binTable}.`{$column}` holds a zero date such as 0000-00-00 on {$rows} row(s) (e.g. file_id ".implode(', ', $fileIds).')'
            .' — the table is kept as it is, and MySQL\'s strict mode, which OpenPNE runs under, refuses the value. Copy the time from the file row (UPDATE file_bin JOIN file …), then re-run.';
    }

    private static function unpaired(string $table, string $key, string $other, string $otherKey, int $total): string
    {
        if ($total <= 0) {
            return '';
        }

        $ids = array_map(
            static fn (object $row): int => (int) $row->{$key},
            DB::select("SELECT `l`.`{$key}` FROM {$table} AS `l` LEFT JOIN {$other} AS `r` ON `r`.`{$otherKey}` = `l`.`{$key}` WHERE `r`.`{$otherKey}` IS NULL ORDER BY `l`.`{$key}` LIMIT ".self::MISMATCH_SAMPLE),
        );
        $more = $total - count($ids);

        return " {$total} {$table} row(s) have no {$other} row ({$key} ".implode(', ', $ids).($more > 0 ? " and {$more} more" : '').').';
    }

    public function snapshot(string $sourcePrefix, ?string $sourceDatabase, RunReport $report): bool
    {
        return $this->attempt(self::SNAPSHOT_KEY, $report, function () use ($sourcePrefix, $sourceDatabase): string {
            $max = DB::scalar('SELECT MAX(`id`) FROM '.InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'file'));

            $this->checkpoint(self::SNAPSHOT_KEY, ['max_file_id' => $max === null ? null : (int) $max]);

            return 'max file.id = '.($max ?? 'none');
        });
    }

    /**
     * Move the source file_bin onto the app's `file_bin` for a --source-prefix / --source-database run.
     * Idempotent across a mid-move crash: an already-moved source (absent) skips; the app drop is
     * skipped when the app file_bin is absent (a prior run dropped it) so the rename still heals.
     */
    public function move(string $sourcePrefix, ?string $sourceDatabase, RunReport $report): bool
    {
        if ($this->inPlace($sourcePrefix, $sourceDatabase)) {
            return true;
        }

        $sourceSchema = $this->sourceSchema($sourceDatabase);
        $sourceTable = $sourcePrefix.'file_bin';
        $sourcePhysical = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'file_bin');

        if (! $this->tableExists($sourceSchema, $sourceTable)) {
            $report->skipped(self::MOVE_KEY, 'source file_bin already moved');
            $this->checkpoint(self::MOVE_KEY);

            return true;
        }

        return $this->attempt(self::MOVE_KEY, $report, function () use ($sourceSchema, $sourceTable, $sourcePhysical): string {
            // Drop the source's own FK first (it references the source `file` — `op_file` under a prefix)
            // so the rename carries no cross-table constraint; rewire() adds the OpenPNE FK afterwards.
            $sourceFk = $this->foreignKey($sourceSchema, $sourceTable);
            if ($sourceFk !== null) {
                DB::statement("ALTER TABLE {$sourcePhysical} DROP FOREIGN KEY `{$sourceFk->constraint_name}`");
            }

            if ($this->appFileBinExists()) {
                if ($this->appFileBinCount() > 0) {
                    throw new RuntimeException('refusing to drop a non-empty app file_bin'); // preflight already rejects this
                }
                DB::statement('DROP TABLE `file_bin`');
            }

            DB::statement("RENAME TABLE {$sourcePhysical} TO `file_bin`");
            $this->checkpoint(self::MOVE_KEY);

            return "moved {$sourcePhysical} into file_bin";
        });
    }

    /** Re-point the app file_bin's file_id FK onto `files`. 3-way idempotent by the referenced table. */
    public function rewire(RunReport $report): bool
    {
        $fk = $this->foreignKey($this->database(), 'file_bin');

        if ($fk !== null && $fk->referenced_table === 'files') {
            $report->skipped(self::REWIRE_KEY, 'file_id already references files');
            $this->checkpoint(self::REWIRE_KEY);

            return true;
        }

        return $this->attempt(self::REWIRE_KEY, $report, function () use ($fk): string {
            if ($fk !== null) {
                DB::statement("ALTER TABLE `file_bin` DROP FOREIGN KEY `{$fk->constraint_name}`");
            }
            // With foreign_key_checks off, ADD FOREIGN KEY is metadata-only and validates no row; with checks on it rebuilds the table.
            $checks = (int) DB::scalar('SELECT @@SESSION.foreign_key_checks');
            DB::statement('SET SESSION foreign_key_checks = 0');
            try {
                DB::statement('ALTER TABLE `file_bin` ADD CONSTRAINT `file_bin_file_id_foreign` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE, ALGORITHM=INPLACE');
            } finally {
                DB::statement("SET SESSION foreign_key_checks = {$checks}");
            }
            $this->checkpoint(self::REWIRE_KEY);

            return 'file_id now references files';
        });
    }

    /**
     * The step failure model for the three DDL phases: one line and a failed checkpoint on a throw,
     * so the runner stops and a re-run resumes here.
     *
     * @param  \Closure(): string  $work  returns the DONE detail
     */
    private function attempt(string $key, RunReport $report, \Closure $work): bool
    {
        $report->started($key);

        // done() stays outside the try: a throwing sink must not flip the committed checkpoint to failed.
        try {
            $detail = $work();
        } catch (Throwable $e) {
            $message = RunReport::failureMessage($e);
            rescue(static fn () => UpgradeState::updateOrCreate(['step_key' => $key], [
                'status' => UpgradeState::STATUS_FAILED,
                'error' => $message,
                'finished_at' => now(),
            ]));
            report($e);
            $report->failed($key, $message, $e);

            return false;
        }

        $report->done($key, $detail);

        return true;
    }

    /** For reset(): drop the app file_bin's FK so DELETEing `files` cannot cascade into the BLOBs. */
    public function dropForeignKey(): void
    {
        $fk = $this->foreignKey($this->database(), 'file_bin');
        if ($fk !== null) {
            DB::statement("ALTER TABLE `file_bin` DROP FOREIGN KEY `{$fk->constraint_name}`");
        }
    }

    public function plan(string $sourcePrefix, ?string $sourceDatabase, RunReport $report): void
    {
        $report->line('PLAN '.self::SNAPSHOT_KEY.': would record MAX(`id`) FROM '.InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'file'));
        if (! $this->inPlace($sourcePrefix, $sourceDatabase)) {
            $report->line('PLAN '.self::MOVE_KEY.': would move '.InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'file_bin').' into file_bin');
        }
        $report->line('PLAN '.self::REWIRE_KEY.': would re-point file_bin.file_id FK onto files');
    }

    private function inPlace(string $sourcePrefix, ?string $sourceDatabase): bool
    {
        return $sourceDatabase === null && $sourcePrefix === '';
    }

    private function sourceSchema(?string $sourceDatabase): string
    {
        return $sourceDatabase ?? $this->database();
    }

    /** The file_bin.file_id FK on a given schema.table, or null. Detected by referenced table, not name. */
    private function foreignKey(string $schema, string $table): ?object
    {
        return DB::selectOne(
            'select rc.constraint_name as constraint_name, kcu.referenced_table_name as referenced_table
               from information_schema.referential_constraints rc
               join information_schema.key_column_usage kcu
                 on kcu.constraint_schema = rc.constraint_schema and kcu.constraint_name = rc.constraint_name
              where rc.constraint_schema = ? and kcu.table_name = ? and kcu.column_name = ?',
            [$schema, $table, 'file_id'],
        );
    }

    private function tableExists(string $schema, string $table): bool
    {
        return DB::selectOne(
            'select 1 from information_schema.tables where table_schema = ? and table_name = ? limit 1',
            [$schema, $table],
        ) !== null;
    }

    private function appFileBinExists(): bool
    {
        return $this->tableExists($this->database(), 'file_bin');
    }

    private function appFileBinCount(): int
    {
        return $this->appFileBinExists() ? (int) DB::scalar('SELECT COUNT(*) FROM `file_bin`') : 0;
    }

    private function database(): string
    {
        return DB::connection()->getDatabaseName();
    }

    /** @param  array<string, mixed>|null  $metadata */
    private function checkpoint(string $key, ?array $metadata = null): void
    {
        $values = ['status' => UpgradeState::STATUS_COMPLETED, 'error' => null, 'finished_at' => now()];
        if ($metadata !== null) {
            $values['metadata'] = $metadata;
        }

        UpgradeState::updateOrCreate(['step_key' => $key], $values);
    }
}
