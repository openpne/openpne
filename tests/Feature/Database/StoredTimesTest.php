<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Casts\CivilDate;
use App\Database\InstantColumns;
use App\Database\StoredTime;
use App\Database\ZoneShift;
use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\SetsSiteTimezone;
use Tests\TestCase;

/** docs/internals/runtime.md, "Site timezone". */
class StoredTimesTest extends TestCase
{
    use RefreshDatabase;
    use SetsSiteTimezone;

    /** Columns that name a day, by table. */
    private const DAYS = [
        'group_events' => ['open_date', 'application_deadline'],
        'home_issues' => ['issue_date'],
        'member_profiles' => ['value_datetime'],
    ];

    /** Times nothing reads. */
    private const UNREAD = ['file_bin' => ['created_at', 'updated_at']];

    protected function setUp(): void
    {
        parent::setUp();

        $this->siteIn('Asia/Tokyo');
    }

    protected function tearDown(): void
    {
        StoredTime::inZone(null);

        parent::tearDown();
    }

    public function test_every_time_column_is_an_instant_listed_as_one_or_a_day(): void
    {
        $columns = [];
        foreach (Schema::getTables(DB::connection()->getDriverName() === 'sqlite' ? null : DB::connection()->getDatabaseName()) as $table) {
            foreach (Schema::getColumns($table['name']) as $column) {
                if (in_array($column['type_name'], ['date', 'datetime', 'timestamp', 'time'], true)) {
                    $columns[] = "{$table['name']}.{$column['name']}";
                }
            }
        }
        $known = [];
        foreach ([InstantColumns::TABLES, self::DAYS, self::UNREAD] as $kind) {
            foreach ($kind as $table => $names) {
                foreach ($names as $name) {
                    $known[] = "{$table}.{$name}";
                }
            }
        }

        $this->assertSame([], array_values(array_diff($columns, $known)), 'Say here whether a new column holds an instant (App\\Database\\InstantColumns) or names a day (DAYS, with the CivilDate cast on its model).');
    }

    public function test_every_model_reads_and_writes_its_times_in_utc(): void
    {
        $without = [];
        $seen = 0;
        foreach (Finder::create()->files()->name('*.php')->in(app_path()) as $file) {
            $class = 'App\\'.strtr(substr($file->getRelativePathname(), 0, -4), '/', '\\');
            // The text first: loading every file of app/ would run what a few of them do when loaded.
            if (preg_match('/^(abstract |final )?class \w+ extends /m', $file->getContents()) !== 1 || ! is_subclass_of($class, Model::class)) {
                continue;
            }
            $seen++;
            if (! in_array(StoresTimesInUtc::class, class_uses_recursive($class), true)) {
                $without[] = $class;
            }
        }

        $this->assertGreaterThan(50, $seen);
        $this->assertSame([], $without, 'These need `use StoresTimesInUtc;`.');
    }

    public function test_an_instant_is_held_in_utc_and_read_on_the_sites_clock(): void
    {
        $at = CarbonImmutable::parse('2026-08-01 08:30:00');
        $diary = Diary::factory()->create(['created_at' => $at]);

        $this->assertSame('2026-07-31 23:30:00', DB::table('diaries')->value('created_at'));
        $this->assertSame('2026-08-01 08:30:00', $diary->fresh()->created_at->toDateTimeString());
        $this->assertSame('2026-08-01T08:30:00+09:00', $diary->fresh()->created_at->toIso8601String());
        $this->assertSame(1, Diary::query()->where('created_at', $at)->count());
        $this->assertSame(1, Diary::query()->where('created_at', $at->setTimezone('America/New_York'))->count());
        $this->assertTrue(StoredTime::parse(DB::table('diaries')->value('created_at'))->equalTo($at));
    }

    public function test_a_string_given_to_a_model_is_on_the_sites_clock(): void
    {
        $diary = Diary::factory()->create();
        $diary->forceFill(['created_at' => '2026-08-01 08:30:00'])->save();

        $this->assertSame('2026-07-31 23:30:00', DB::table('diaries')->value('created_at'));
        $this->assertFalse($diary->fresh()->forceFill(['created_at' => '2026-08-01 08:30:00'])->isDirty());
        $this->assertTrue($diary->fresh()->forceFill(['created_at' => '2026-08-01 08:30:01'])->isDirty());
    }

    public function test_a_day_is_held_as_written_and_a_changed_copy_does_not_reach_the_row(): void
    {
        $event = GroupEvent::factory()->create(['open_date' => '2026-08-01', 'application_deadline' => null])->fresh();

        $this->assertSame('2026-08-01 00:00:00', DB::table('group_events')->value('open_date'));
        $this->assertSame('2026-08-01 00:00:00 Asia/Tokyo', $event->open_date->format('Y-m-d H:i:s e'));
        $event->open_date->addDay();
        $this->assertFalse($event->isDirty());
        $this->assertFalse($event->fill(['open_date' => CarbonImmutable::parse('2026-08-01 21:00:00')])->isDirty());
        $this->assertSame('2026-08-02 00:00:00', CivilDate::format(CarbonImmutable::parse('2026-08-02 23:59:59')));
    }

    public function test_an_object_of_phps_own_keeps_its_instant_in_a_repeated_hour(): void
    {
        $this->siteIn('America/New_York');

        foreach (['2026-11-01 05:30:00', '2026-11-01 06:30:00'] as $utc) {
            $at = new DateTimeImmutable($utc, new DateTimeZone('UTC'))->setTimezone(new DateTimeZone('America/New_York'));
            $this->assertSame($utc, new Diary()->fromDateTime($at));
        }
    }

    public function test_the_two_passes_of_a_repeated_hour_stay_apart(): void
    {
        $this->siteIn('America/New_York');
        $first = CarbonImmutable::parse('2026-11-01T05:30:00Z')->setTimezone('America/New_York');
        $second = $first->addHour();
        $this->assertSame($first->toDateTimeString(), $second->toDateTimeString());

        $message = GroupMessage::factory()->create(['created_at' => $first]);
        $this->assertTrue($message->fresh()->created_at->equalTo($first));
        $this->assertTrue($message->forceFill(['created_at' => $second])->isDirty());
        $message->save();
        $this->assertTrue($message->fresh()->created_at->equalTo($second));
        $this->assertSame(0, GroupMessage::query()->where('created_at', '<=', $first)->count());
    }

    /** @return iterable<string, array{string}> */
    public static function zones(): iterable
    {
        foreach (['Asia/Tokyo', 'America/New_York', 'Europe/London', 'Australia/Lord_Howe', 'America/St_Johns', 'Pacific/Apia', 'UTC'] as $zone) {
            yield $zone => [$zone];
        }
    }

    #[DataProvider('zones')]
    public function test_the_sql_reads_a_wall_clock_as_php_does_and_leads_back(string $name): void
    {
        $zone = new DateTimeZone($name);
        $utc = new DateTimeZone('UTC');
        [$from, $to] = ['2010-01-01 00:00:00', '2039-12-31 00:00:00'];
        $walls = [];
        foreach ([...$zone->getTransitions(strtotime("{$from} UTC"), strtotime("{$to} UTC")), ['ts' => strtotime('2026-06-01 UTC')]] as ['ts' => $at]) {
            foreach (range(-14 * 3600, 14 * 3600, 1800) as $near) {
                foreach ([-1, 0, 1] as $second) {
                    $wall = gmdate('Y-m-d H:i:s', $at + $near + $second);
                    if ($wall >= $from && $wall <= $to) {
                        $walls[$wall] = true;
                    }
                }
            }
        }
        $driver = DB::getDriverName();
        [$toUtc, $toWall] = [ZoneShift::toUtc($zone, $from, $to)->sql('created_at', $driver), ZoneShift::toWall($zone, $from, $to)->sql('created_at', $driver)];
        foreach (array_chunk(array_keys($walls), 400) as $chunk) {
            $rows = implode(' UNION ALL ', array_map(static fn (string $wall): string => $driver === 'sqlite' ? "SELECT '{$wall}' AS created_at" : "SELECT CAST('{$wall}' AS DATETIME) AS created_at", $chunk));
            foreach (DB::select("SELECT created_at AS wall, {$toUtc} AS moved, {$toWall} AS shown FROM ({$rows}) AS t") as $row) {
                $php = new DateTimeImmutable($row->wall, $zone)->setTimezone($utc)->format('Y-m-d H:i:s');
                $back = new DateTimeImmutable($row->moved, $utc)->setTimezone($zone)->format('Y-m-d H:i:s');
                $this->assertTrue($row->moved === $php || $back === $row->wall, "{$name} {$row->wall}: {$row->moved}, PHP {$php}");
                $this->assertSame(new DateTimeImmutable($row->wall, $utc)->setTimezone($zone)->format('Y-m-d H:i:s'), $row->shown);
            }
        }
    }
}
