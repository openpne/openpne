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
            // Neither engine takes back what a run that was cut off had done.
            if (! Schema::hasColumn($name, 'sticker')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->string('sticker', 16)->nullable();
                });
            }
            DB::connection()->getDriverName() === 'sqlite' ? $this->pointOnSqlite($name) : $this->pointOnMysql($name);
        }
    }

    /** A column that is added empty may bring its foreign key along, where Laravel would copy the whole table to add one. */
    private function pointOnSqlite(string $name): void
    {
        if (! Schema::hasColumn($name, 'sticker_id')) {
            DB::statement("alter table \"{$name}\" add column \"sticker_id\" integer references \"stickers\" (\"id\") on delete set null");
        }
        // A run of this migration's first form, cut off, left the column without its key.
        if (! $this->pointsAtStickers($name)) {
            $this->addForeignKey($name);
        }
        if (! Schema::hasIndex($name, ['sticker_id'])) {
            Schema::table($name, function (Blueprint $table): void {
                $table->index('sticker_id');
            });
        }
    }

    private function pointOnMysql(string $name): void
    {
        if (! Schema::hasColumn($name, 'sticker_id')) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('sticker_id')->nullable();
            });
        }
        if ($this->pointsAtStickers($name)) {
            return;
        }

        // With the checks on, InnoDB copies the whole table to add the key: minutes for millions of comments. No row
        // names a sticker yet, so there is nothing to check.
        $checks = (int) (DB::scalar('select @@session.foreign_key_checks') ?? 1);
        DB::statement('set session foreign_key_checks = 0');
        try {
            $this->addForeignKey($name);
        } finally {
            DB::statement("set session foreign_key_checks = {$checks}");
        }
    }

    private function addForeignKey(string $name): void
    {
        Schema::table($name, function (Blueprint $table): void {
            $table->foreign('sticker_id')->references('id')->on('stickers')->nullOnDelete();
        });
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
