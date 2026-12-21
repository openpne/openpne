<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\Concerns\HasLinkCard;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\LinkCard;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;

class ReexamineLinkCardsAfterBareUrlReadingChangedTest extends ReexamineMarkdownLinkCardsTest
{
    protected function migration(): Migration
    {
        return require database_path('migrations/2026_12_21_000001_reexamine_link_cards_after_bare_url_reading_changed.php');
    }

    public function test_it_names_every_table_with_a_link_card(): void
    {
        $tables = [];
        foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php')->depth(0) as $file) {
            $class = 'App\\Models\\'.$file->getBasename('.php');
            if (class_exists($class) && is_subclass_of($class, Model::class) && in_array(HasLinkCard::class, class_uses_recursive($class), true)) {
                $tables[] = (new $class)->getTable();
            }
        }

        $this->assertEqualsCanonicalizing($tables, $this->migration()::CARD_TABLES, 'A model given HasLinkCard after this migration is left out of its CARD_TABLES: exclude its table here instead.');
    }

    public function test_it_offers_a_body_of_any_format_with_a_card_to_the_read_path_again(): void
    {
        $synced = now()->subDay()->startOfSecond();
        $card = LinkCard::factory()->create();

        $plain = Diary::factory()->create(['format' => 'plain', 'body' => 'see WWW.example.org']);
        $comment = DiaryComment::factory()->create(['body' => 'see wWw.example.org']);
        $post = TimelinePost::factory()->create(['body' => 'see www.example.org']);
        $plainWithout = Diary::factory()->create(['format' => 'plain', 'body' => 'no link']);
        $commentWithout = DiaryComment::factory()->create(['body' => 'no link']);

        foreach ([$plain, $comment, $post] as $record) {
            DB::table($record->getTable())->where('id', $record->id)->update(['link_card_id' => $card->id, 'link_card_synced_at' => $synced]);
        }
        foreach ([$plainWithout, $commentWithout] as $record) {
            DB::table($record->getTable())->where('id', $record->id)->update(['link_card_synced_at' => $synced]);
        }

        $this->migration()->up();

        $row = fn (Model $record): object => DB::table($record->getTable())->where('id', $record->id)->first();
        foreach ([$plain, $comment, $post] as $record) {
            $this->assertNull($row($record)->link_card_synced_at, $record->getTable());
            $this->assertSame($card->id, (int) $row($record)->link_card_id);
        }
        foreach ([$plainWithout, $commentWithout] as $record) {
            $this->assertNotNull($row($record)->link_card_synced_at, $record->getTable());
        }
    }
}
