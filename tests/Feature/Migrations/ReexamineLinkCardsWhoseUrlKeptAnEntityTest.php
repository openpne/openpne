<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Database\StoredTime;
use App\Models\Diary;
use App\Models\GroupMessage;
use App\Models\LinkCard;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReexamineLinkCardsWhoseUrlKeptAnEntityTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_23_000003_reexamine_link_cards_whose_url_kept_an_entity.php');
    }

    public function test_it_names_the_tables_the_first_reexamination_did(): void
    {
        $first = require database_path('migrations/2026_12_19_000001_reexamine_link_cards_after_the_url_cut_changed.php');

        $this->assertSame($first::TABLES, $this->migration()::TABLES);
    }

    public function test_it_offers_only_a_carded_body_with_an_entity_after_a_url_again(): void
    {
        $updated = now()->subWeek()->startOfSecond();
        $card = LinkCard::factory()->create();
        $entity = 'https://example.com/?a=1&amp;b=2';

        $again = [
            Diary::factory()->create(['body' => "see {$entity}"]),
            TimelinePost::factory()->create(['body' => $entity]),
            GroupMessage::factory()->create(['body' => $entity]),
        ];
        $kept = [
            Diary::factory()->create(['body' => 'https://example.com/?a=1&b=2']),
            Diary::factory()->create(['body' => 'Q&amp;A at https://example.com/']),
        ];
        $cardless = Diary::factory()->create(['body' => $entity]);

        foreach ([...$again, ...$kept, $cardless] as $record) {
            DB::table($record->getTable())->where('id', $record->id)->update([
                'link_card_id' => $record->is($cardless) ? null : $card->id,
                'link_card_synced_at' => now(),
                'updated_at' => $updated,
            ]);
        }

        $this->migration()->up();

        $row = fn (Model $record): object => DB::table($record->getTable())->where('id', $record->id)->first();
        foreach ($again as $record) {
            $this->assertNull($row($record)->link_card_synced_at, $record->getTable());
            $this->assertSame($card->id, (int) $row($record)->link_card_id);
            $this->assertSame(StoredTime::format($updated), (string) $row($record)->updated_at);
        }
        foreach ([...$kept, $cardless] as $record) {
            $this->assertNotNull($row($record)->link_card_synced_at, (string) $record->body);
        }
    }

    public function test_it_reaches_past_the_first_chunk_of_rows(): void
    {
        Diary::factory()->count(1001)->create(['body' => 'https://example.com/?a=1&amp;b=2']);
        DB::table('diaries')->update(['link_card_id' => LinkCard::factory()->create()->id, 'link_card_synced_at' => now()]);

        $this->migration()->up();

        $this->assertSame(0, DB::table('diaries')->whereNotNull('link_card_synced_at')->count());
    }
}
