<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Post-walk pass starting each table whose ids are in OpenPNE 3 URLs at the source's next id. The
 * walk leaves it one past the highest row copied, which hands a new record the address of a deleted
 * one that old links still name.
 */
final class IdSequenceCarryover implements Phase
{
    public const VERSION = '1';

    public const KEY = 'id_sequence_carryover';

    /** @var array<string, string> target table => the source table its ids come from */
    private const TABLES = [
        'members' => 'member',
        'files' => 'file',
        'diaries' => 'diary',
        'timeline_posts' => 'activity_data',
        'group_messages' => 'activity_data',
        'groups' => 'community',
        'group_topics' => 'community_topic',
        'group_events' => 'community_event',
        'direct_messages' => 'message',
    ];

    public function plan(RunReport $report): void
    {
        $report->line('PLAN would number new records from where OpenPNE 3 left off, so none takes the address of a deleted one.');
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return self::tables($targetTables, $sourceTables) === [] ? [] : [self::KEY];
    }

    /**
     * @param  list<string>  $targetTables
     * @param  list<string>  $sourceTables
     * @return array<string, string>
     */
    private static function tables(array $targetTables, array $sourceTables): array
    {
        return array_filter(self::TABLES, fn (string $source, string $target) => in_array($target, $targetTables, true) && in_array($source, $sourceTables, true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  list<string>  $targetTables
     * @param  list<string>  $sourceTables
     */
    public function run(array $targetTables, array $sourceTables, string $sourcePrefix, ?string $sourceDatabase, RunReport $report): bool
    {
        $tables = self::tables($targetTables, $sourceTables);
        if ($tables === []) {
            return true;
        }

        if (UpgradeState::query()->where('step_key', self::KEY)->where('status', UpgradeState::STATUS_COMPLETED)->exists()) {
            $report->skipped(self::KEY, 'already completed');

            return true;
        }

        $report->started(self::KEY);

        try {
            UpgradeState::updateOrCreate(['step_key' => self::KEY], [
                'status' => UpgradeState::STATUS_RUNNING,
                'started_at' => now(),
                'finished_at' => null,
                'rows_affected' => null,
                'error' => null,
            ]);

            $moved = 0;
            foreach ($tables as $target => $source) {
                $next = self::nextId(InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, $source));
                if ($next === null || $next <= (int) self::nextId("`{$target}`")) {
                    continue;
                }

                DB::statement("ALTER TABLE `{$target}` AUTO_INCREMENT = {$next}");
                $moved++;
            }

            // DDL commits by itself, so the checkpoint follows it; repeating the pass changes nothing.
            UpgradeState::updateOrCreate(['step_key' => self::KEY], [
                'status' => UpgradeState::STATUS_COMPLETED,
                'rows_affected' => $moved,
                'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            rescue(static fn () => UpgradeState::updateOrCreate(['step_key' => self::KEY], [
                'status' => UpgradeState::STATUS_FAILED,
                'error' => RunReport::failureMessage($e),
                'finished_at' => now(),
            ]));
            report($e);

            $report->failed(self::KEY, RunReport::failureMessage($e), $e);

            return false;
        }

        $report->done(self::KEY, "{$moved} tables moved on to the source's next id", $moved);

        return true;
    }

    /**
     * Null when the table was never written. Read from the definition: information_schema answers
     * from statistics up to a day old.
     */
    private static function nextId(string $table): ?int
    {
        $definition = array_values((array) DB::selectOne("SHOW CREATE TABLE {$table}"))[1];

        return preg_match('/^\).*? AUTO_INCREMENT=(\d+)/m', (string) $definition, $match) === 1 ? (int) $match[1] : null;
    }
}
