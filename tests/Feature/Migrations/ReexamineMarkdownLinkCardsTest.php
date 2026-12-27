<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Database\StoredTime;
use App\Models\Concerns\HasLinkCard;
use App\Models\Diary;
use App\Models\GroupTopic;
use App\Models\LinkCard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class ReexamineMarkdownLinkCardsTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_19_000003_reexamine_markdown_link_cards_after_urls_moved_after_parsing.php');
    }

    public function test_it_names_every_table_with_a_link_card_and_a_format(): void
    {
        $tables = [];
        foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php')->depth(0) as $file) {
            $class = 'App\\Models\\'.$file->getBasename('.php');
            if (class_exists($class) && is_subclass_of($class, Model::class) && in_array(HasLinkCard::class, class_uses_recursive($class), true)
                && Schema::hasColumn((new $class)->getTable(), 'format')) {
                $tables[] = (new $class)->getTable();
            }
        }

        $this->assertEqualsCanonicalizing($tables, $this->migration()::TABLES, 'A model given HasLinkCard and a format after this migration is left out of its TABLES: exclude its table here instead.');
    }

    public function test_it_offers_every_examined_markdown_body_to_the_read_path_again_and_nothing_else(): void
    {
        $synced = now()->subDay()->startOfSecond();
        $updated = now()->subWeek()->startOfSecond();
        $card = LinkCard::factory()->create();

        $withCard = Diary::factory()->create(['format' => 'markdown', 'body' => 'https://e.com/a\_b']);
        $escapedScheme = Diary::factory()->create(['format' => 'markdown', 'body' => 'https&#x3A;//e.com/a']);
        $escapedWww = GroupTopic::factory()->create(['format' => 'markdown', 'body' => 'www\.example.org/a']);
        $plain = Diary::factory()->create(['format' => 'plain', 'body' => 'https://e.com/a']);
        $unexamined = Diary::factory()->create(['format' => 'markdown', 'body' => 'https://e.com/b']);

        foreach ([[$withCard, $card->id], [$escapedScheme, null], [$escapedWww, null], [$plain, $card->id]] as [$record, $cardId]) {
            DB::table($record->getTable())->where('id', $record->id)->update(['link_card_id' => $cardId, 'link_card_synced_at' => $synced, 'updated_at' => $updated]);
        }
        DB::table('diaries')->where('id', $unexamined->id)->update(['updated_at' => $updated]);

        $this->migration()->up();

        $row = fn (Model $record): object => DB::table($record->getTable())->where('id', $record->id)->first();
        foreach ([$withCard, $escapedScheme, $escapedWww, $unexamined] as $record) {
            $this->assertNull($row($record)->link_card_synced_at, "{$record->getTable()} {$record->id}");
        }
        $this->assertNotNull($row($plain)->link_card_synced_at);
        $this->assertSame($card->id, (int) $row($withCard)->link_card_id);
        foreach ([$withCard, $escapedScheme, $escapedWww, $plain, $unexamined] as $record) {
            $this->assertSame(StoredTime::format($updated), (string) $row($record)->updated_at);
        }
    }

    public function test_it_updates_once_per_chunk_of_existing_rows_however_sparse_the_ids(): void
    {
        $first = Diary::factory()->create(['format' => 'markdown', 'body' => 'a']);
        $far = Diary::factory()->create(['format' => 'markdown', 'body' => 'b']);
        DB::table('diaries')->where('id', $far->id)->update(['id' => $first->id + 1_000_000]);
        DB::table('diaries')->update(['link_card_synced_at' => now()]);

        $updates = 0;
        DB::listen(function (QueryExecuted $query) use (&$updates): void {
            $updates += str_starts_with(strtolower($query->sql), 'update') ? 1 : 0;
        });
        $this->migration()->up();

        $this->assertSame(0, DB::table('diaries')->whereNotNull('link_card_synced_at')->count());
        $this->assertSame(1, $updates);
    }

    public function test_it_reaches_past_the_first_chunk_of_rows(): void
    {
        Diary::factory()->count(1001)->create(['format' => 'markdown', 'body' => 'a']);
        DB::table('diaries')->update(['link_card_synced_at' => now()]);

        $this->migration()->up();

        $this->assertSame(0, DB::table('diaries')->whereNotNull('link_card_synced_at')->count());
    }
}
