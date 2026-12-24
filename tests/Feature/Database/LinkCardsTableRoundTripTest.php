<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** DatabaseMigrations rather than RefreshDatabase, whose transaction SQLite may not rebuild a referenced table in. */
class LinkCardsTableRoundTripTest extends TestCase
{
    use DatabaseMigrations;

    public function test_the_tables_round_trip(): void
    {
        $create = require database_path('migrations/2026_08_06_000001_create_link_cards_table.php');
        $attach = require database_path('migrations/2026_08_06_000002_add_link_card_to_body_tables.php');
        $index = require database_path('migrations/2026_08_07_000001_index_link_card_id_on_sqlite.php');
        $talk = require database_path('migrations/2026_08_21_000001_add_link_card_to_group_messages.php');
        $comments = require database_path('migrations/2026_08_21_000002_add_link_card_to_comment_tables.php');
        $internal = require database_path('migrations/2026_08_25_000001_add_internal_pointer_to_link_cards.php');
        $lines = require database_path('migrations/2026_12_26_000001_create_body_link_cards_table.php');

        $this->assertTrue(Schema::hasTable('link_cards'));
        $this->assertTrue(Schema::hasColumn('diaries', 'link_card_id'));

        // Newest first and every one of them: MySQL refuses to drop a table another still references
        // (errno 3730), SQLite refuses to drop a column an index still names, and each lane passes
        // the other's failure.
        $lines->down();
        $internal->down();
        $comments->down();
        $talk->down();
        $index->down();
        $attach->down();
        $this->assertFalse(Schema::hasColumn('diaries', 'link_card_id'));
        $this->assertFalse(Schema::hasColumn('group_messages', 'link_card_id'));
        $this->assertFalse(Schema::hasColumn('diary_comments', 'link_card_id'));
        $this->assertFalse(Schema::hasColumn('link_cards', 'internal_context'));

        $create->down();
        $this->assertFalse(Schema::hasTable('link_cards'));

        $create->up();
        $attach->up();
        $index->up();
        $talk->up();
        $comments->up();
        $internal->up();
        $lines->up();

        $this->assertTrue(Schema::hasTable('link_cards'));
        $this->assertTrue(Schema::hasColumn('diaries', 'link_card_id'));
        $this->assertTrue(Schema::hasColumn('timeline_posts', 'link_card_synced_at'));
        $this->assertTrue(Schema::hasColumn('group_messages', 'link_card_synced_at'));
        $this->assertTrue(Schema::hasColumn('diary_comments', 'link_card_synced_at'));
        $this->assertTrue(Schema::hasColumn('link_cards', 'internal_record_id'));
        $this->assertTrue(Schema::hasTable('body_link_cards'));
    }
}
