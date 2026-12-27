<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Database\InstantColumns;
use App\Database\StoredTime;
use App\Database\StoredTimeConversion;
use App\Database\TimesToUtc;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\Member;
use DateTimeZone;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\SetsSiteTimezone;
use Tests\TestCase;

/** A site whose times are still on its own clock, as every release before the move left them. */
class TimesToUtcTest extends TestCase
{
    use RefreshDatabase;
    use SetsSiteTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siteIn('Asia/Tokyo');
        $this->travelTo('2026-12-27 12:00:00');
        // The migrations wrote these by the machine's clock, which goes past the one above.
        DB::table('site_reactions')->update(['created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        DB::table(StoredTimeConversion::PROGRESS)->delete();
        StoredTime::inZone('Asia/Tokyo');
    }

    protected function tearDown(): void
    {
        app()->maintenanceMode()->deactivate();

        parent::tearDown();
    }

    private function move(?array &$said = null): TimesToUtc
    {
        return new TimesToUtc(DB::connection(), InstantColumns::TABLES, function (string $line) use (&$said): void {
            $said[] = $line;
        });
    }

    /** @return list<string> */
    private function createdAt(string $table = 'diaries'): array
    {
        return DB::table($table)->orderBy('id')->pluck('created_at')->all();
    }

    public function test_an_instant_moves_to_utc_and_a_day_stays(): void
    {
        $diary = Diary::factory()->create(['created_at' => '2026-12-01 08:00:00']);
        $event = GroupEvent::factory()->create(['open_date' => '2027-01-10', 'application_deadline' => '2027-01-05', 'open_time' => '19:00']);
        $this->assertSame(['2026-12-01 08:00:00'], $this->createdAt());

        $this->move($said)->convert();

        $this->assertSame(['2026-11-30 23:00:00'], $this->createdAt());
        $this->assertSame('2026-12-01 08:00:00', $diary->fresh()->created_at->toDateTimeString());
        $this->assertSame(['2027-01-10', '2027-01-05', '19:00'], [$event->fresh()->open_date->toDateString(), $event->fresh()->application_deadline->toDateString(), $event->fresh()->open_time]);
        $this->assertStringContainsString('Times read as Asia/Tokyo. The newest is 2026-12-27 12:00:00', $said[0]);
        $this->assertContains('diaries: 1 rows', $said);
    }

    public function test_nothing_moves_twice_and_the_way_back_leads_to_what_was_there(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-01 08:00:00', 'link_card_synced_at' => null]);

        $this->move()->convert();
        $this->move()->convert();
        $this->assertSame(['2026-11-30 23:00:00'], $this->createdAt());
        Diary::factory()->create(['created_at' => '2026-12-27 10:00:00']);

        // The zone it was read in, whatever the site's has become since.
        config(['app.timezone' => 'Europe/London']);
        $this->move($said)->takeBack();
        $this->assertSame('Asia/Tokyo', StoredTime::zone());
        $this->assertStringContainsString('APP_TIMEZONE=Asia/Tokyo', end($said));
        $this->move()->takeBack();
        $this->assertSame(['2026-12-01 08:00:00', '2026-12-27 10:00:00'], $this->createdAt());
        $this->assertDatabaseCount(StoredTimeConversion::PROGRESS, 0);
    }

    public function test_a_run_cut_off_within_a_table_goes_on_where_it_stopped(): void
    {
        foreach (range(1, 7) as $hour) {
            Diary::factory()->create(['created_at' => "2026-12-01 1{$hour}:00:00"]);
        }
        $utc = array_map(static fn (int $hour): string => "2026-12-01 0{$hour}:00:00", range(2, 8));
        $run = fn (int $parts): StoredTimeConversion => new StoredTimeConversion(DB::connection(), new DateTimeZone('Asia/Tokyo'), function () use (&$parts): void {
            if (--$parts === 0) {
                throw new RuntimeException('cut off');
            }
        }, rows: 3);

        foreach ([1 => 3, 2 => 6] as $moved) {
            try {
                $run(1)->toUtc(['diaries' => ['created_at']]);
                $this->fail('the run was to be cut off');
            } catch (RuntimeException $e) {
                $this->assertSame('cut off', $e->getMessage());
            }
            $this->assertSame([...array_slice($utc, 0, $moved), ...array_map(static fn (int $hour): string => "2026-12-01 1{$hour}:00:00", range($moved + 1, 7))], $this->createdAt());
        }

        $run(0)->toUtc(['diaries' => ['created_at']]);
        $this->assertSame($utc, $this->createdAt());

        try {
            $run(1)->toWall();
        } catch (RuntimeException) {
        }
        try {
            $run(0)->toUtc(['diaries' => ['created_at']]);
            $this->fail('it went forward from the middle of the way back');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('migrate:rollback', $e->getMessage());
        }
        $run(0)->toWall();
        $this->assertSame('2026-12-01 11:00:00', $this->createdAt()[0]);
        $this->assertSame('2026-12-01 17:00:00', $this->createdAt()[6]);
    }

    public function test_a_move_begun_in_one_zone_goes_on_in_it_whatever_the_settings_say_by_then(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-01 08:00:00']);
        Member::query()->update(['created_at' => '2026-12-01 09:00:00']);
        new TimesToUtc(DB::connection(), ['diaries' => ['created_at']])->convert();
        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();
        config(['app.timezone' => 'Europe/London']);

        $this->artisan('openpne:stored-times')->expectsOutputToContain('Run `php artisan migrate` to finish: it keeps to Asia/Tokyo')->assertSuccessful();
        event(new MigrationsStarted('up'));
        $this->assertSame('Asia/Tokyo', StoredTime::zone());

        $this->move($said)->convert();

        $this->assertSame(['2026-11-30 23:00:00'], $this->createdAt());
        $this->assertSame(['2026-12-01 00:00:00'], array_values(array_unique($this->createdAt('members'))));
        $this->assertStringContainsString('Times read as Asia/Tokyo', $said[0]);
        $this->assertSame(['Asia/Tokyo'], DB::table(StoredTimeConversion::PROGRESS)->distinct()->pluck('zone')->all());

        $this->expectExceptionMessage('were begun as Asia/Tokyo');
        DB::table(StoredTimeConversion::PROGRESS)->where('table_name', 'diaries')->update(['state' => 'to_utc']);
        new StoredTimeConversion(DB::connection(), new DateTimeZone('Europe/London'))->toUtc(['diaries' => ['created_at']]);
    }

    public function test_a_column_noticed_later_is_moved_by_itself_and_comes_back_with_the_rest(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 09:00:00']);
        new TimesToUtc(DB::connection(), ['diaries' => ['created_at']])->convert();
        $this->assertSame('2026-12-01 09:00:00', DB::table('diaries')->value('updated_at'));

        new TimesToUtc(DB::connection(), ['diaries' => ['created_at', 'updated_at']])->convert();
        $this->assertSame(['2026-11-30 23:00:00', '2026-12-01 00:00:00'], array_values((array) DB::table('diaries')->first(['created_at', 'updated_at'])));

        new TimesToUtc(DB::connection(), [])->takeBack();
        $this->assertSame(['2026-12-01 08:00:00', '2026-12-01 09:00:00'], array_values((array) DB::table('diaries')->first(['created_at', 'updated_at'])));
        $this->assertDatabaseCount(StoredTimeConversion::PROGRESS, 0);
    }

    public function test_a_way_back_cut_off_between_two_tables_is_known_as_one(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-01 08:00:00']);
        $this->move()->convert();

        try {
            new TimesToUtc(DB::connection(), [], fn (string $line) => str_starts_with($line, 'members') ? throw new RuntimeException('cut off') : null)->takeBack();
            $this->fail('the way back was to be cut off');
        } catch (RuntimeException $e) {
            $this->assertSame('cut off', $e->getMessage());
        }
        $this->assertSame(['2026-12-01 08:00:00'], $this->createdAt());

        $this->assertSame('migrate:rollback', $this->move()->unfinished());
        $this->artisan('openpne:stored-times')->expectsOutputToContain('Run `php artisan migrate:rollback` to finish')->assertSuccessful();
        foreach ([fn () => event(new MigrationsStarted('up')), fn () => $this->move()->convert()] as $forward) {
            try {
                $forward();
                $this->fail('it went forward from the middle of the way back');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('migrate:rollback', $e->getMessage());
            }
        }

        event(new MigrationsStarted('down'));
        $this->move()->takeBack();
        $this->assertNull($this->move()->unfinished());
        $this->assertDatabaseCount(StoredTimeConversion::PROGRESS, 0);
    }

    public function test_a_way_back_does_not_start_from_the_middle_of_the_way_there(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-01 08:00:00']);
        $this->move()->convert();
        DB::table(StoredTimeConversion::PROGRESS)->where('table_name', 'group_topics')->update(['state' => 'to_utc']);

        foreach ([fn () => event(new MigrationsStarted('down')), fn () => $this->move()->takeBack()] as $back) {
            try {
                $back();
                $this->fail('it went back from the middle of the way there');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('`php artisan migrate`', $e->getMessage());
            }
            $this->assertSame(['2026-11-30 23:00:00'], $this->createdAt());
        }

        // Cut off between two tables: every mark says that its column is done, and the migration has not run.
        DB::table(StoredTimeConversion::PROGRESS)->update(['state' => 'in_utc']);
        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();
        $this->expectExceptionMessage('finish `php artisan migrate` first');
        event(new MigrationsStarted('down'));
    }

    public function test_a_date_with_zeros_stays_and_does_not_stop_the_rest(): void
    {
        $zeros = ['0000-00-00 00:00:00', '2026-00-00 00:00:00', '2026-12-00 08:00:00'];
        $ids = Diary::factory()->count(4)->create(['created_at' => '2026-12-01 08:00:00'])->modelKeys();
        $server = DB::getDriverName() !== 'sqlite';
        $mode = $server ? DB::scalar('SELECT @@SESSION.sql_mode') : null;
        if ($server) {
            DB::statement("SET SESSION sql_mode = ''");
        }
        foreach ($zeros as $i => $zero) {
            DB::table('diaries')->where('id', $ids[$i])->update(['created_at' => $zero]);
        }
        if ($server) {
            DB::statement('SET SESSION sql_mode = ?', [$mode]);
        }

        $this->move()->convert();
        $this->assertSame([...$zeros, '2026-11-30 23:00:00'], $this->createdAt());
        $this->move()->takeBack();
        $this->assertSame([...$zeros, '2026-12-01 08:00:00'], $this->createdAt());
        $this->assertSame($mode, $server ? DB::scalar('SELECT @@SESSION.sql_mode') : null);
    }

    public function test_times_ahead_of_now_say_that_the_zone_is_wrong_and_nothing_moves(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-27 11:59:00']);
        $before = $this->createdAt();
        config(['app.timezone' => 'UTC']);

        try {
            $this->move()->convert();
            $this->fail('times written in Tokyo were read as UTC');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('OPENPNE_STORED_TIMEZONE', $e->getMessage());
        }
        $this->assertSame($before, $this->createdAt());
        $this->assertFalse(app()->isDownForMaintenance());

        // Named by the operator, the zone of the times and the site's own may differ.
        config(['openpne.stored_timezone' => 'Asia/Tokyo']);
        $this->move()->convert();
        $this->assertSame(['2026-12-27 02:59:00'], $this->createdAt());
    }

    public function test_the_site_is_down_while_its_times_move_and_stays_so_after_a_failure(): void
    {
        Diary::factory()->create();
        $down = [];

        new TimesToUtc(DB::connection(), ['diaries' => ['created_at']], function (string $line) use (&$down): void {
            if (str_starts_with($line, 'diaries')) {
                $down[] = app()->isDownForMaintenance();
            }
        })->convert();
        $this->assertSame([true], $down);
        $this->assertFalse(app()->isDownForMaintenance());

        DB::table(StoredTimeConversion::PROGRESS)->delete();
        try {
            new TimesToUtc(DB::connection(), ['diaries' => ['created_at']], fn (string $line) => str_starts_with($line, 'diaries') ? throw new RuntimeException('failed') : null)->convert();
        } catch (RuntimeException) {
        }
        $this->assertTrue(app()->isDownForMaintenance());

        $this->move($said)->convert();
        $this->assertStringContainsString('php artisan up', end($said));
    }

    public function test_a_site_in_utc_and_one_without_members_change_nothing(): void
    {
        DB::table('site_reactions')->update(['created_at' => '2026-12-01 08:00:00']);
        $this->move($said)->convert();
        $this->assertSame('2026-11-30 23:00:00', DB::table('site_reactions')->value('created_at'));
        $this->assertNull($said, 'whoever installs a new site is told nothing of it');

        DB::table(StoredTimeConversion::PROGRESS)->delete();
        config(['app.timezone' => 'UTC']);
        $this->travelTo('2027-01-02 00:00:00');
        Member::factory()->create();
        $this->move()->convert();
        $this->assertSame('2026-11-30 23:00:00', DB::table('site_reactions')->value('created_at'));
        $this->assertSame('in_utc', DB::table(StoredTimeConversion::PROGRESS)->where('table_name', 'site_reactions')->value('state'));
    }

    public function test_migrations_before_the_move_keep_to_the_sites_clock(): void
    {
        event(new MigrationsStarted('up'));
        $this->assertSame('UTC', StoredTime::zone());

        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();
        event(new MigrationsStarted('up'));
        $this->assertSame('Asia/Tokyo', StoredTime::zone());

        $this->move()->convert();
        $this->assertSame('UTC', StoredTime::zone());
    }

    public function test_a_wrong_zone_is_refused_before_the_migrations_that_come_first(): void
    {
        Diary::factory()->create(['created_at' => '2026-12-27 11:59:00']);
        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();
        config(['app.timezone' => 'UTC']);

        $this->expectExceptionMessage('Nothing was changed');
        event(new MigrationsStarted('up'));
    }

    public function test_the_command_answers_on_a_database_without_tables(): void
    {
        config(['database.connections.empty' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('empty');

        try {
            $this->artisan('openpne:stored-times')->expectsOutputToContain('no tables yet')->assertSuccessful();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public function test_a_release_not_in_place_yet_says_which_database_to_name(): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.absent' => ['driver' => 'sqlite', 'database' => '/nowhere/database.sqlite', 'prefix' => '']]);
        DB::setDefaultConnection('absent');

        try {
            $this->artisan('openpne:stored-times')
                ->expectsOutputToContain('There is no database at /nowhere/database.sqlite')
                ->expectsOutputToContain('DB_DATABASE=/path/to/site/database/database.sqlite php artisan openpne:stored-times')
                ->assertFailed();
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
