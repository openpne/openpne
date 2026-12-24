<?php

namespace App\Upgrade\Runner;

use App\Models\UpgradeState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Post-walk pass rewriting OpenPNE 3 carrier-emoji codes to Unicode in member-authored text; MySQL
 * only (REGEXP, utf8mb4 preflight). Progress is an id cursor, not a draining predicate: unmapped
 * codes stay literal, so the cursor advances past every fetched chunk whether or not a row changed,
 * and restarting from 0 is still idempotent.
 */
final class EmojiTransform implements Phase
{
    public const VERSION = '1';

    public const W_NO_ROOM = 'W-EMOJI-NO-ROOM';

    private const SAMPLE = 5;

    /** MySQL ER_DATA_TOO_LONG. */
    private const TOO_LONG = 1406;

    /**
     * Member-authored free-text columns only. Operator-authored configuration text (community
     * category names, mail templates, navigation labels, profile definitions / options /
     * translations, banners, sns settings) is left untouched: the carrier-emoji input path was the
     * mobile member UI, not the admin console.
     *
     * @var array<string, list<string>>
     */
    private const TABLES = [
        'members' => ['name'],
        'member_profiles' => ['value'],
        'diaries' => ['title', 'body'],
        'diary_comments' => ['body'],
        'groups' => ['name', 'description'],
        'group_topics' => ['name', 'body'],
        'group_topic_comments' => ['body'],
        'group_events' => ['name', 'body', 'open_date_comment', 'area'],
        'group_event_comments' => ['body'],
        'direct_messages' => ['subject', 'body'],
        'timeline_posts' => ['body'],
        'group_messages' => ['body'],
    ];

    // Double-escaped so the MySQL string literal yields `\[` and `\]` for the regex engine, literal
    // brackets rather than a character class.
    private const CODE_REGEXP = '\\\\[[ies]:[0-9]{1,3}\\\\]';

    // Bounds the per-transaction row count; progress is the id cursor, not a draining predicate.
    private const CHUNK = 500;

    public function plan(RunReport $report): void
    {
        $report->line('PLAN would rewrite OpenPNE 3 carrier-emoji codes to Unicode across '.count(self::TABLES).' member-authored text tables.');
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return array_map(static fn (string $table): string => 'emoji_'.$table, array_values(array_intersect(array_keys(self::TABLES), $targetTables)));
    }

    /** @param list<string> $targetTables this run's step target tables (skip tables the run does not own) */
    public function run(array $targetTables, RunReport $report): bool
    {
        if (! $this->assertUtf8mb4($report, $this->checkpointKeys($targetTables, [])[0] ?? 'emoji')) {
            return false;
        }

        foreach (self::TABLES as $table => $columns) {
            if (! in_array($table, $targetTables, true)) {
                continue;
            }

            $key = 'emoji_'.$table;

            if (Checkpoint::isCompleted($key)) {
                $report->skipped($key, 'already completed');

                continue;
            }

            if (! $this->transformTable($table, $columns, $key, $report)) {
                return false;
            }
        }

        return true;
    }

    /**
     * utf8mb4 or abort: on a utf8mb3 connection MySQL mangles every non-BMP emoji to '?' as it writes
     * the converted value, silently corrupting the data this pass exists to repair.
     */
    private function assertUtf8mb4(RunReport $report, string $key): bool
    {
        $charset = DB::selectOne('SELECT @@character_set_connection AS charset')->charset ?? '';

        if ($charset !== 'utf8mb4') {
            // Recorded on the first table's key so the status command sees the pass as failed.
            $message = "connection charset is '{$charset}', expected utf8mb4 (non-BMP emoji would be lost).";
            rescue(static fn () => UpgradeState::updateOrCreate(['step_key' => $key], ['status' => UpgradeState::STATUS_FAILED, 'error' => $message, 'finished_at' => now()]));
            $report->failed($key, $message);

            return false;
        }

        return true;
    }

    /** @param list<string> $columns */
    private function transformTable(string $table, array $columns, string $key, RunReport $report): bool
    {
        $report->started($key);

        try {
            // The RUNNING write below omits metadata, so a prior run's last_id cursor survives it and
            // the resume starts there.
            $metadata = UpgradeState::query()->where('step_key', $key)->value('metadata');
            $cursor = is_array($metadata) ? (int) ($metadata['last_id'] ?? 0) : 0;

            Checkpoint::running($key);

            $changed = 0;
            // Kept beside the cursor, so a resumed run still names the rows an earlier one passed.
            $noRoom = is_array($metadata) ? ($metadata['no_room'] ?? []) : [];

            while (true) {
                $rows = DB::table($table)
                    ->select(array_merge(['id'], $columns))
                    ->where('id', '>', $cursor)
                    ->where(function ($query) use ($columns): void {
                        foreach ($columns as $column) {
                            $query->orWhereRaw("`{$column}` REGEXP '".self::CODE_REGEXP."'");
                        }
                    })
                    ->orderBy('id')
                    ->limit(self::CHUNK)
                    ->get();

                if ($rows->isEmpty()) {
                    break;
                }

                $changed += DB::transaction(function () use ($table, $columns, $rows, &$noRoom): int {
                    return $this->convertChunk($table, $columns, $rows, $noRoom);
                });

                // Advance past the chunk's last id even when nothing changed: an unmapped code survives
                // conversion, so rescanning the same rows would never terminate.
                $cursor = (int) $rows->last()->id;
                UpgradeState::updateOrCreate(['step_key' => $key], ['metadata' => ['last_id' => $cursor, 'no_room' => $noRoom]]);
            }

            if ($noRoom !== []) {
                $report->warning(new Warning(self::W_NO_ROOM, self::noRoomMessage($table, count($noRoom), array_slice($noRoom, 0, self::SAMPLE)), count($noRoom)));
            }

            Checkpoint::completed($key, $changed);

            $report->done($key, "{$changed} rows", $changed);

            return true;
        } catch (Throwable $e) {
            Checkpoint::failed($key, $e, $report);

            return false;
        }
    }

    /**
     * Convert every code-bearing column of each fetched row, writing only the columns that actually
     * changed — an all-unmapped row updates nothing, so its updated_at is left intact. A body near its
     * column's size can grow past it, an emoji taking more bytes than its code: that row keeps its
     * codes and joins $noRoom. Returns the number of rows written.
     *
     * @param  list<string>  $columns
     * @param  Collection<int, object>  $rows
     * @param  list<int>  $noRoom
     */
    private function convertChunk(string $table, array $columns, Collection $rows, array &$noRoom): int
    {
        $changed = 0;

        foreach ($rows as $row) {
            $update = [];

            foreach ($columns as $column) {
                $value = $row->{$column};

                if ($value === null) {
                    continue;
                }

                $converted = EmojiMap::convert($value);

                if ($converted !== $value) {
                    $update[$column] = $converted;
                }
            }

            if ($update !== []) {
                try {
                    DB::table($table)->where('id', $row->id)->update($update);
                    $changed++;
                } catch (QueryException $e) {
                    if (($e->errorInfo[1] ?? null) !== self::TOO_LONG) {
                        throw $e;
                    }
                    $noRoom = array_values(array_unique([...$noRoom, (int) $row->id]));
                }
            }
        }

        return $changed;
    }

    /** @param  list<int>  $ids */
    public static function noRoomMessage(string $table, int $rows, array $ids): string
    {
        return "{$rows} row(s) of `{$table}` keep their carrier-emoji codes such as [i:1] (ids ".implode(', ', $ids).') — the text all but fills its column, and as emoji it would not fit. Nothing is lost: shorten the text there if the codes should go.';
    }
}
