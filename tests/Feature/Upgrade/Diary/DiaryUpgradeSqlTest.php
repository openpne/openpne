<?php

namespace Tests\Feature\Upgrade\Diary;

use App\Models\Diary;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\Visibility;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\DiaryUpgrade;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsSiteTimezone;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class DiaryUpgradeSqlTest extends UpgradeSqlTestCase
{
    use SetsSiteTimezone;

    protected function sourceTables(): array
    {
        return ['diary'];
    }

    public function test_preserves_id_owner_and_timestamps(): void
    {
        $owner = Member::factory()->create();
        $this->seedSourceDiary(4321, $owner->getKey());

        $this->runUpgrade();

        // id and timestamps come from the source row, not the upgrade run's clock.
        $this->assertDatabaseHas('diaries', [
            'id' => 4321,
            'member_id' => $owner->getKey(),
            'created_at' => Carbon::parse('2018-03-04 12:34:56'),
            'updated_at' => Carbon::parse('2019-06-07 01:02:03'),
        ]);
    }

    /** Raw strings on both sides: what OpenPNE 3's clock showed, and what the database holds. */
    public function test_a_time_on_the_old_servers_clock_lands_in_utc(): void
    {
        $this->siteIn('America/New_York');
        $owner = Member::factory()->create();
        $this->seedSourceDiary(1, $owner->getKey(), ['created_at' => '2018-03-04 12:34:56', 'updated_at' => '2018-07-04 12:34:56']);

        $this->runUpgrade();

        $this->assertEquals(
            (object) ['created_at' => '2018-03-04 17:34:56', 'updated_at' => '2018-07-04 16:34:56'],
            DB::table('diaries')->where('id', 1)->first(['created_at', 'updated_at']),
        );
    }

    /** Both values are outside what a TIMESTAMP column accepts. */
    public function test_preserves_dates_before_1970_and_after_2038(): void
    {
        $owner = Member::factory()->create();
        $this->seedSourceDiary(1, $owner->getKey(), ['created_at' => '1960-01-01 00:00:00', 'updated_at' => '2040-01-01 00:00:00']);

        $this->runUpgrade();

        $this->assertDatabaseHas('diaries', [
            'id' => 1,
            'created_at' => Carbon::parse('1960-01-01 00:00:00'),
            'updated_at' => Carbon::parse('2040-01-01 00:00:00'),
        ]);
    }

    public function test_preserves_long_text_title_and_body(): void
    {
        // OpenPNE 3 diary.title/body are TEXT; a >255-char value must not truncate.
        $owner = Member::factory()->create();
        $longTitle = str_repeat('あ', 500);
        $longBody = str_repeat('本文', 5000);
        $this->seedSourceDiary(1, $owner->getKey(), ['title' => $longTitle, 'body' => $longBody]);

        $this->runUpgrade();

        $diary = Diary::findOrFail(1);
        $this->assertSame($longTitle, $diary->title);
        $this->assertSame($longBody, $diary->body);
    }

    public function test_maps_public_flag_and_is_open_to_visibility(): void
    {
        $owner = Member::factory()->create();
        $this->seedSourceDiary(1, $owner->getKey(), ['public_flag' => 1, 'is_open' => 0]);
        $this->seedSourceDiary(2, $owner->getKey(), ['public_flag' => 1, 'is_open' => 1]);
        $this->seedSourceDiary(3, $owner->getKey(), ['public_flag' => 2, 'is_open' => 0]);
        $this->seedSourceDiary(4, $owner->getKey(), ['public_flag' => 3, 'is_open' => 0]);
        $this->seedSourceDiary(5, $owner->getKey(), ['public_flag' => 4, 'is_open' => 0]);
        // is_open on a non-SNS row is anomalous; the restrictive flag wins.
        $this->seedSourceDiary(6, $owner->getKey(), ['public_flag' => 2, 'is_open' => 1]);

        $this->runUpgrade();

        $this->assertSame(Visibility::Members, Diary::findOrFail(1)->visibility);
        $this->assertSame(Visibility::Open, Diary::findOrFail(2)->visibility);
        $this->assertSame(Visibility::Friends, Diary::findOrFail(3)->visibility);
        $this->assertSame(Visibility::Private, Diary::findOrFail(4)->visibility);
        $this->assertSame(Visibility::Open, Diary::findOrFail(5)->visibility);
        $this->assertSame(Visibility::Friends, Diary::findOrFail(6)->visibility);
    }

    public function test_tags_migrated_bodies_as_op3(): void
    {
        // OpenPNE 3 diary bodies carry <op:*> decoration, so every migrated row is tagged op3.
        $owner = Member::factory()->create();
        $this->seedSourceDiary(1, $owner->getKey());

        $this->runUpgrade();

        $this->assertSame(BodyFormat::Op3, Diary::findOrFail(1)->format);
    }

    public function test_unknown_public_flag_aborts_the_copy(): void
    {
        // An unrecognised flag maps to NULL; the NOT NULL visibility column rejects it,
        // so the upgrade fails loudly instead of storing an out-of-range value.
        $owner = Member::factory()->create();
        $this->seedSourceDiary(1, $owner->getKey(), ['public_flag' => 99]);

        $this->expectException(QueryException::class);
        $this->runUpgrade();
    }

    private function runUpgrade(): void
    {
        DB::statement((new InsertSelectCompiler)->compile(new DiaryUpgrade));
    }

    private function seedSourceDiary(int $id, int $memberId, array $overrides = []): void
    {
        DB::table('diary')->insert(array_merge([
            'id' => $id,
            'member_id' => $memberId,
            'title' => 'Legacy title',
            'body' => 'Legacy body',
            'public_flag' => 1,
            'is_open' => 0,
            'has_images' => 0,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ], $overrides));
    }
}
