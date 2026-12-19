<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Every table with a link card and a format column when this was written. */
    public const TABLES = ['diaries', 'group_topics', 'group_events'];

    private const CHUNK = 1000;

    // Which bare URLs a Markdown body links changed after these markers were set, including URLs written with
    // an escape or an entity that holds neither `://` nor `www.` in the source (docs/internals/link-cards.md, "What does not reach back").
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $after = 0;
            while (($upTo = $this->lastIdOfNextChunk($table, $after)) !== null) {
                DB::table($table)
                    ->where('id', '>', $after)
                    ->where('id', '<=', $upTo)
                    ->where('format', 'markdown')
                    ->whereNotNull('link_card_synced_at')
                    ->update(['link_card_synced_at' => null]);
                $after = $upTo;
            }
        }
    }

    private function lastIdOfNextChunk(string $table, int $after): ?int
    {
        $next = DB::table($table)->where('id', '>', $after);
        $id = (clone $next)->orderBy('id')->offset(self::CHUNK - 1)->value('id') ?? $next->max('id');

        return $id === null ? null : (int) $id;
    }

    // The next view examines each body once, under the reading of whichever version is running.
    public function down(): void {}
};
