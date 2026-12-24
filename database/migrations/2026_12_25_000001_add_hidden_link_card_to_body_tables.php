<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The card the author took off the body. No foreign key: it is only compared with link_card_id, so one that
 * names a deleted card hides nothing.
 */
return new class extends Migration
{
    private const TABLES = [
        'diaries', 'group_topics', 'group_events', 'timeline_posts', 'group_messages',
        'diary_comments', 'group_topic_comments', 'group_event_comments',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            // MySQL keeps the tables of a run that was cut off.
            if (Schema::hasColumn($table, 'hidden_link_card_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $table): void {
                $table->unsignedBigInteger('hidden_link_card_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('hidden_link_card_id');
            });
        }
    }
};
