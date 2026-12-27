<?php

namespace App\Upgrade\Runner;

use App\Auth\PasswordScheme;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Throwable;

/**
 * Post-walk pass wrapping every imported bare OpenPNE 3 MD5 as bcrypt(md5hex) with password_scheme =
 * md5_bcrypt, so no bare MD5 rests in the target. The bare-MD5 predicate never matches a wrapped
 * row, so the pass is idempotent and a failed run resumes by rescanning.
 */
final class PasswordWrap implements Phase
{
    public const VERSION = '1';

    private const KEYS = ['members' => 'password_wrap_members'];

    private const BARE_MD5 = '^[0-9a-f]{32}$';

    // Rows per process. Each costs a full bcrypt; the chunk bounds the per-transaction time, not memory.
    private const CHUNK = 200;

    /** Far above what 200 hashes take on a slow CPU: it only keeps a stuck process from holding the run. */
    private const PROCESS_TIMEOUT = 600;

    /**
     * Explicitly bcrypt, since the scheme is named md5_bcrypt and a default-hasher change must not
     * alter what this produces. Cost 10 meets the password-storage floor while keeping a whole-fleet
     * import tractable (12 would quadruple the CPU time); the first login rehashes to the app default.
     */
    private const WRAP_COST = 10;

    /**
     * @param  int  $processes  how many PHP processes hash at once; every write stays in this one
     * @param  int  $chunk  rows per process at a time
     */
    public function __construct(private readonly int $processes = 1, private readonly int $chunk = self::CHUNK) {}

    public function plan(RunReport $report): void
    {
        $report->line('PLAN would wrap imported bare-MD5 passwords as bcrypt(md5) with password_scheme=md5_bcrypt (members).');
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return array_values(array_intersect_key(self::KEYS, array_flip($targetTables)));
    }

    /** @param list<string> $targetTables this run's step target tables (skip tables the run does not own) */
    public function run(array $targetTables, RunReport $report): bool
    {
        foreach (self::KEYS as $table => $key) {
            if (! in_array($table, $targetTables, true)) {
                continue;
            }

            if (Checkpoint::isCompleted($key)) {
                $report->skipped($key, 'already completed');

                continue;
            }

            if (! $this->wrapTable($table, $key, $report)) {
                return false;
            }
        }

        return true;
    }

    private function wrapTable(string $table, string $key, RunReport $report): bool
    {
        $report->started($key);

        try {
            Checkpoint::running($key);

            $wrapped = 0;

            while (true) {
                $rows = DB::table($table)
                    ->select(['id', 'password'])
                    ->whereRaw("`password` REGEXP '".self::BARE_MD5."'")
                    ->orderBy('id')
                    ->limit($this->chunk * $this->processes)
                    ->get();

                if ($rows->isEmpty()) {
                    break;
                }

                $hashes = $this->hash($rows->pluck('password', 'id')->all());

                DB::transaction(function () use ($table, $hashes): void {
                    foreach ($hashes as $id => $hash) {
                        DB::table($table)->where('id', $id)->update([
                            'password' => $hash,
                            'password_scheme' => PasswordScheme::Md5Bcrypt->value,
                        ]);
                    }
                });

                $wrapped += $rows->count();
                $report->progress($key, "{$wrapped} rows so far");
            }

            Checkpoint::completed($key, $wrapped);

            $report->done($key, "{$wrapped} rows", $wrapped);

            return true;
        } catch (Throwable $e) {
            Checkpoint::failed($key, $e, $report);

            return false;
        }
    }

    /**
     * @param  array<int, string>  $md5s  by member id
     * @return array<int, string> the bcrypt of each, by member id
     */
    private function hash(array $md5s): array
    {
        if ($this->processes === 1) {
            return self::bcrypt($md5s);
        }

        $tasks = [];
        foreach (array_chunk($md5s, $this->chunk, preserve_keys: true) as $part) {
            $tasks[] = static fn (): array => self::bcrypt($part);
        }

        try {
            return array_replace(...Concurrency::driver('process')->run($tasks, self::PROCESS_TIMEOUT));
        } catch (Throwable $e) {
            // The cause may be missing from $e: a fatal error is printed to the process's stdout, which it does not quote.
            throw new RuntimeException('a process hashing the passwords failed, which running again without --processes avoids: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * @param  array<int, string>  $md5s
     * @return array<int, string>
     */
    private static function bcrypt(array $md5s): array
    {
        return array_map(static fn (string $md5): string => Hash::driver('bcrypt')->make($md5, ['rounds' => self::WRAP_COST]), $md5s);
    }
}
