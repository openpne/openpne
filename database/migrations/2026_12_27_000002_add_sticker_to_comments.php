<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What messages got with their stickers, for the comments and the timeline's replies: the look their words are
 * drawn in, and the registered picture they were sent as.
 * InnoDB backs a foreign key with an index and SQLite backs none, so those are added on the SQLite lane only.
 */
return new class extends Migration
{
    private const TABLES = ['diary_comments', 'group_topic_comments', 'group_event_comments', 'timeline_posts'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            // MySQL keeps the tables of a run that was cut off.
            if (! Schema::hasColumn($name, 'sticker')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->string('sticker', 16)->nullable();
                });
            }
            if (! Schema::hasColumn($name, 'sticker_id')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->unsignedBigInteger('sticker_id')->nullable();
                });
            }
            if (! $this->pointsAtStickers($name)) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->foreign('sticker_id')->references('id')->on('stickers')->nullOnDelete();
                });
            }
            if (DB::connection()->getDriverName() === 'sqlite') {
                Schema::table($name, function (Blueprint $table): void {
                    $table->index('sticker_id');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropIndex(['sticker_id']);
                });
            }
            Schema::table($name, function (Blueprint $table): void {
                // Before the column: InnoDB refuses to drop the constraint's index while it stands.
                $table->dropForeign(['sticker_id']);
                $table->dropColumn(['sticker', 'sticker_id']);
            });
        }
    }

    private function pointsAtStickers(string $table): bool
    {
        foreach (Schema::getForeignKeys($table) as $key) {
            if ($key['columns'] === ['sticker_id']) {
                return true;
            }
        }

        return false;
    }
};
