<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Every table with a link card and a format column when this was written. */
    public const TABLES = ['diaries', 'group_topics', 'group_events'];

    /** Every table whose model used HasLinkCard when this was written. */
    public const CARD_TABLES = ['diaries', 'diary_comments', 'group_topics', 'group_topic_comments', 'group_events', 'group_event_comments', 'timeline_posts', 'group_messages'];

    private const CHUNK = 1000;

    // Which bare URLs a body links changed after these markers were set: in Markdown a URL straight after Japanese, markup or a cut URL now links, and in any format a bare `www.` host, which may be the card's URL, no longer does.
    public function up(): void
    {
        foreach (self::CARD_TABLES as $table) {
            $markdown = in_array($table, self::TABLES, true);
            $after = 0;
            while (($upTo = $this->lastIdOfNextChunk($table, $after)) !== null) {
                DB::table($table)
                    ->where('id', '>', $after)
                    ->where('id', '<=', $upTo)
                    ->whereNotNull('link_card_synced_at')
                    ->where(fn ($query) => $markdown
                        ? $query->where('format', 'markdown')->orWhereNotNull('link_card_id')
                        : $query->whereNotNull('link_card_id'))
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
