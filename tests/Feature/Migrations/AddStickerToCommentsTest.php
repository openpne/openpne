<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\Sticker;
use App\Models\TimelinePost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DatabaseMigrations rather than RefreshDatabase: the migration's DDL commits on MySQL, and the next
 * test needs the stock schema back.
 */
class AddStickerToCommentsTest extends TestCase
{
    use DatabaseMigrations;

    private const TABLES = ['diary_comments', 'group_topic_comments', 'group_event_comments', 'timeline_posts'];

    public function test_posts_and_their_replies_stay_and_a_deleted_sticker_leaves_the_post(): void
    {
        $this->migration()->down();
        $post = TimelinePost::factory()->create();
        $reply = TimelinePost::factory()->create(['in_reply_to_id' => $post->getKey()]);

        $this->migration()->up();

        $this->assertSame([$post->getKey(), $reply->getKey()], DB::table('timeline_posts')->orderBy('id')->pluck('id')->all());
        $sticker = Sticker::factory()->create()->getKey();
        DB::table('timeline_posts')->where('id', $reply->getKey())->update(['sticker_id' => $sticker]);
        DB::table('stickers')->delete($sticker);
        $this->assertSame([null], DB::table('timeline_posts')->where('id', $reply->getKey())->pluck('sticker_id')->all());
    }

    /** @return array<string, array{int}> */
    public static function stops(): array
    {
        return ['nothing done' => [0], 'the look' => [1], 'and the column' => [2], 'and its key or index' => [3], 'all of one table' => [4]];
    }

    /** The migration's first form, which sites that follow main may have run, added the key after the column on SQLite too. */
    public function test_a_column_left_without_its_key_gets_one(): void
    {
        $migration = $this->migration();
        $migration->down();
        Schema::table('timeline_posts', fn (Blueprint $table) => $table->string('sticker', 16)->nullable());
        Schema::table('timeline_posts', fn (Blueprint $table) => $table->unsignedBigInteger('sticker_id')->nullable());

        $migration->up();

        $this->assertContains(['sticker_id'], array_column(Schema::getForeignKeys('timeline_posts'), 'columns'));
    }

    #[DataProvider('stops')]
    public function test_a_run_that_was_cut_off_goes_on_where_it_stopped(int $done): void
    {
        $migration = $this->migration();
        $migration->down();
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $steps = [
            fn (Blueprint $table) => $table->string('sticker', 16)->nullable(),
            fn (Blueprint $table) => $table->unsignedBigInteger('sticker_id')->nullable(),
            fn (Blueprint $table) => $table->foreign('sticker_id')->references('id')->on('stickers')->nullOnDelete(),
            fn (Blueprint $table) => $sqlite ? $table->index('sticker_id') : null,
        ];
        if ($sqlite) {
            // There the column and its key come in one statement.
            $steps[1] = fn () => DB::statement('alter table "diary_comments" add column "sticker_id" integer references "stickers" ("id") on delete set null');
            $steps[2] = fn () => null;
        }
        foreach (array_slice($steps, 0, $done) as $step) {
            Schema::table('diary_comments', $step);
        }

        $migration->up();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'sticker'));
            $this->assertCount(1, array_filter(Schema::getForeignKeys($table), fn (array $key) => $key['columns'] === ['sticker_id']
                && $key['foreign_table'] === 'stickers' && $key['on_delete'] === 'set null'), $table);
            $this->assertCount(1, array_filter(Schema::getIndexes($table), fn (array $index) => $index['columns'] === ['sticker_id']), $table);
        }
        if (! $sqlite) {
            $this->assertSame(1, (int) DB::scalar('select @@session.foreign_key_checks'));
        }
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_27_000002_add_sticker_to_comments.php');
    }
}
