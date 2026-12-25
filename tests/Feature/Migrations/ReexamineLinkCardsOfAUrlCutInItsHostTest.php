<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Database\StoredTime;
use App\Jobs\SyncLinkCard;
use App\LinkCard\LinkCardSettings;
use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\GroupMessage;
use App\Models\LinkCard;
use App\Models\TimelinePost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReexamineLinkCardsOfAUrlCutInItsHostTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_24_000002_reexamine_link_cards_of_a_url_cut_in_its_host.php');
    }

    public function test_it_names_the_tables_the_first_reexamination_did(): void
    {
        $first = require database_path('migrations/2026_12_19_000001_reexamine_link_cards_after_the_url_cut_changed.php');

        $this->assertSame($first::TABLES, $this->migration()::TABLES);
    }

    public function test_it_offers_only_a_body_whose_card_is_of_a_bare_host_again(): void
    {
        $updated = now()->subWeek()->startOfSecond();
        $host = $this->card('https://www.example');
        $body = 'https://www.example.例え.jp/a';

        $again = [
            [Diary::factory()->create(['body' => $body]), $host],
            [TimelinePost::factory()->create(['body' => $body]), $host],
            [GroupMessage::factory()->create(['body' => $body]), $host],
        ];
        $kept = [
            [Diary::factory()->create(['body' => 'https://example.com/']), $this->card('https://example.com/')],
            [Diary::factory()->create(['body' => 'https://example.com?a=1']), $this->card('https://example.com?a=1')],
            [Diary::factory()->create(['body' => $body]), null],
        ];
        foreach ([...$again, ...$kept] as [$record, $card]) {
            DB::table($record->getTable())->where('id', $record->id)->update([
                'link_card_id' => $card?->id,
                'link_card_synced_at' => now(),
                'updated_at' => $updated,
            ]);
        }

        $this->migration()->up();

        foreach ($again as [$record]) {
            $row = DB::table($record->getTable())->where('id', $record->id)->first();
            $this->assertNull($row->link_card_synced_at, $record->getTable());
            $this->assertSame(StoredTime::format($updated), (string) $row->updated_at);

            (new SyncLinkCard($record::class, (int) $record->id))->handle(app(LinkCardSettings::class));
            $row = DB::table($record->getTable())->where('id', $record->id)->first();
            $this->assertNull($row->link_card_id, $record->getTable());
            $this->assertNotNull($row->link_card_synced_at);
        }
        foreach ($kept as [$record]) {
            $this->assertNotNull(DB::table('diaries')->where('id', $record->id)->value('link_card_synced_at'), (string) $record->body);
        }
    }

    private function card(string $url): LinkCard
    {
        return LinkCard::factory()->create(['url' => $url, 'url_hash' => LinkUrl::hash($url)]);
    }
}
