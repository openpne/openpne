<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The cards of a diary, topic or event, one for each line that is only a URL, and of its other links those
 * whose card the author took off. A row fills one of the three
 * owner columns, so that its owner's deletion takes it along.
 */
return new class extends Migration
{
    private const OWNERS = ['diary_id' => 'diaries', 'group_topic_id' => 'group_topics', 'group_event_id' => 'group_events'];

    private const CHUNK = 1000;

    public function up(): void
    {
        // Left by a run that was cut short, before anything was written to it.
        Schema::dropIfExists('body_link_cards');
        Schema::create('body_link_cards', function (Blueprint $table): void {
            $table->id();
            foreach (self::OWNERS as $column => $owner) {
                $table->foreignId($column)->nullable()->constrained($owner)->cascadeOnDelete();
            }
            $table->foreignId('link_card_id')->index()->constrained('link_cards')->cascadeOnDelete();
            $table->boolean('is_hidden')->default(false);
            foreach (array_keys(self::OWNERS) as $column) {
                $table->unique([$column, 'link_card_id']);
            }
        });

        // A body examined before this had its first URL looked at alone. The next view reads it again.
        foreach (self::OWNERS as $table) {
            $after = 0;
            while (($upTo = $this->lastIdOfNextChunk($table, $after)) !== null) {
                DB::table($table)
                    ->where('id', '>', $after)
                    ->where('id', '<=', $upTo)
                    ->whereNotNull('link_card_synced_at')
                    ->where('body', 'like', '%://%')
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

    public function down(): void
    {
        Schema::dropIfExists('body_link_cards');
    }
};
