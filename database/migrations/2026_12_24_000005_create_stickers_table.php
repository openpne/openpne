<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The pictures a site or a group offers as stickers, and which one a message was sent as.
 * InnoDB backs a foreign key with an index and SQLite backs none, so those are added on the SQLite lane only.
 */
return new class extends Migration
{
    private const MESSAGES = ['group_messages', 'direct_messages'];

    public function up(): void
    {
        Schema::create('stickers', function (Blueprint $table): void {
            $table->id();
            // Null for the site's own.
            $table->foreignId('group_id')->nullable()->index()->constrained('groups')->cascadeOnDelete();
            $table->string('name', 32);
            // files.id is a signed INT. Null only while the row's picture is being stored.
            $table->integer('file_id')->nullable()->index();
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->integer('sort_order')->nullable();
            $table->datetimes();
        });

        foreach (self::MESSAGES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('sticker_id')->nullable()->constrained('stickers')->nullOnDelete();
            });
            if (DB::connection()->getDriverName() === 'sqlite') {
                Schema::table($name, function (Blueprint $table): void {
                    $table->index('sticker_id');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::MESSAGES as $name) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropIndex(['sticker_id']);
                });
            }
            Schema::table($name, function (Blueprint $table): void {
                // Before the column: InnoDB refuses to drop the constraint's index while it stands.
                $table->dropForeign(['sticker_id']);
                $table->dropColumn('sticker_id');
            });
        }

        Schema::dropIfExists('stickers');
    }
};
