<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Member;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationsAggregateKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_round_trips_over_existing_rows_and_a_second_run_changes_nothing(): void
    {
        $migration = $this->migration();
        $member = Member::factory()->create();

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('notifications', 'aggregate_key'));
        $this->row($member);
        $this->row($member);

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('notifications', 'notifications_aggregate_unique', 'unique'));
        $this->assertSame(2, DB::table('notifications')->whereNull('aggregate_key')->count());
    }

    public function test_a_null_key_never_collides_and_a_repeated_key_is_refused(): void
    {
        $member = Member::factory()->create();
        $this->row($member);
        $this->row($member);
        $this->row($member, 'reaction:diary:1');
        $this->row(Member::factory()->create(), 'reaction:diary:1');

        $this->expectException(QueryException::class);
        $this->row($member, 'reaction:diary:1');
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_15_000001_add_aggregate_key_to_notifications.php');
    }

    private function row(Member $member, ?string $key = null): void
    {
        DB::table('notifications')->insert(array_filter([
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'notifiable_type' => $member->getMorphClass(),
            'notifiable_id' => $member->getKey(),
            'data' => '{}',
            'aggregate_key' => $key,
            'created_at' => now(),
            'updated_at' => now(),
        ], fn ($value) => $value !== null));
    }
}
