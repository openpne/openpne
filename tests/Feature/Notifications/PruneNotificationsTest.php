<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Member;
use App\Support\PruneNotifications;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SqliteBindLimit;
use Tests\TestCase;

class PruneNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use SqliteBindLimit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_a_row_goes_90_days_after_it_was_read_or_180_days_after_it_was_written_unread(): void
    {
        $kept = [
            'read 90 days ago' => $this->row(now()->subDays(200), now()->subDays(90)),
            'read today, long after it was written' => $this->row(now()->subDays(400), now()),
            'unread for 180 days' => $this->row(now()->subDays(180)),
            'without a date' => $this->row(null),
        ];
        $this->row(now()->subDays(91), now()->subDays(91));
        $this->row(now()->subDays(90)->subSecond(), now()->subDays(90)->subSecond());
        $this->row(now()->subDays(180)->subSecond());

        $this->artisan('openpne:prune-notifications')->expectsOutput('3 rows removed.')->assertSuccessful();

        $this->assertEqualsCanonicalizing(array_values($kept), DB::table('notifications')->pluck('id')->all());
    }

    public function test_it_reaches_every_row_of_a_table_longer_than_one_step(): void
    {
        $member = Member::factory()->create();
        foreach (array_chunk(range(1, 12000), 100) as $part) {
            DB::table('notifications')->insert(array_map(fn (int $n): array => $this->values($member, $n % 3 === 0 ? now() : now()->subDays(200)), $part));
        }

        $removed = $this->withinSqliteBindLimit(fn (): int => PruneNotifications::run()['removed']);

        $this->assertSame(8000, $removed);
        $this->assertSame(4000, DB::table('notifications')->count());
    }

    public function test_a_row_read_while_it_is_being_deleted_stays(): void
    {
        $id = $this->row(now()->subDays(200));
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'select "id", "read_at"') || str_starts_with($query->sql, 'select `id`, `read_at`')) {
                DB::table('notifications')->whereNull('read_at')->update(['read_at' => now()]);
            }
        });

        $this->assertSame(0, PruneNotifications::run()['removed']);
        $this->assertDatabaseHas('notifications', ['id' => $id]);
    }

    public function test_a_run_out_of_time_begins_nothing_more(): void
    {
        $this->row(now()->subDays(200));

        $this->assertSame(['removed' => 0, 'finished' => false], PruneNotifications::run(0.0));
        $this->assertSame(['removed' => 1, 'finished' => true], PruneNotifications::run(5.0));
    }

    public function test_a_signed_in_request_prunes_on_a_host_without_cron_and_walks_a_finished_table_once_a_day(): void
    {
        config(['cache.default' => 'array']);
        $this->row(now()->subDays(200));

        $this->actingAs(Member::factory()->create())->get('/dashboard');
        $this->assertDatabaseCount('notifications', 0);

        $this->row(now()->subDays(200));
        $this->travel(1)->hours();
        $this->get('/dashboard');
        $this->assertDatabaseCount('notifications', 1);

        $this->travel(1)->days();
        $this->get('/dashboard');
        $this->assertDatabaseCount('notifications', 0);
    }

    private function row(?CarbonInterface $created, ?CarbonInterface $read = null): string
    {
        $values = $this->values(Member::factory()->create(), $created, $read);
        DB::table('notifications')->insert($values);

        return $values['id'];
    }

    /** @return array<string, mixed> */
    private function values(Member $member, ?CarbonInterface $created, ?CarbonInterface $read = null): array
    {
        return [
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'notifiable_type' => $member->getMorphClass(),
            'notifiable_id' => $member->getKey(),
            'data' => '{}',
            'read_at' => $read,
            'created_at' => $created,
            'updated_at' => $created,
        ];
    }
}
