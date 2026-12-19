<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Every table whose model used HasLinkCard when this was written; a table given one later may lack the column here. */
    public const TABLES = ['diaries', 'diary_comments', 'group_topics', 'group_topic_comments', 'group_events', 'group_event_comments', 'timeline_posts', 'group_messages'];

    private const CHUNK = 1000;

    // Where a bare URL ends changed after these markers were set (docs/internals/link-cards.md, "What does not reach back").
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $after = 0;
            while (($upTo = $this->lastIdOfNextChunk($table, $after)) !== null) {
                DB::table($table)
                    ->where('id', '>', $after)
                    ->where('id', '<=', $upTo)
                    ->whereNotNull('link_card_synced_at')
                    ->where(fn ($query) => $query->where('body', 'like', '%://%')->orWhere('body', 'like', '%www.%'))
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

    // The next view examines each body once, under the cut of whichever version is running.
    public function down(): void {}
};
