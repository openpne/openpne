<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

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

    protected function tearDown(): void
    {
        // DDL commits the test transaction on MySQL, so the rows would otherwise outlive the test.
        DB::table('notifications')->delete();

        parent::tearDown();
    }

    public function test_it_round_trips_over_existing_rows_and_a_second_run_changes_nothing(): void
    {
        $migration = $this->migration();

        try {
            $migration->down();
            $migration->down();
            $this->assertFalse(Schema::hasColumn('notifications', 'aggregate_key'));
            $this->row(1);
            $this->row(1);
        } finally {
            // Always back to up(): a failure here would otherwise leave the process's remaining tests without the column.
            $migration->up();
        }

        $migration->up();
        $this->assertTrue(Schema::hasIndex('notifications', 'notifications_aggregate_unique', 'unique'));
        $this->assertSame(2, DB::table('notifications')->whereNull('aggregate_key')->count());
    }

    public function test_a_null_key_never_collides_and_a_repeated_key_is_refused(): void
    {
        $this->row(1);
        $this->row(1);
        $this->row(1, 'reaction:diary:1');
        $this->row(2, 'reaction:diary:1');

        $this->expectException(QueryException::class);
        $this->row(1, 'reaction:diary:1');
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_15_000001_add_aggregate_key_to_notifications.php');
    }

    private function row(int $memberId, ?string $key = null): void
    {
        DB::table('notifications')->insert(array_filter([
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'notifiable_type' => 'member',
            'notifiable_id' => $memberId,
            'data' => '{}',
            'aggregate_key' => $key,
            'created_at' => now(),
            'updated_at' => now(),
        ], fn ($value) => $value !== null));
    }
}
