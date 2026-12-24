<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RequestNotesMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const COLUMNS = ['friend_requests' => 'note', 'group_join_requests' => 'note', 'groups' => 'pending_admin_note'];

    public function test_it_round_trips_and_a_second_run_changes_nothing(): void
    {
        $migration = $this->migration();

        $migration->up();
        $this->assertSame(array_keys(self::COLUMNS), $this->tablesWithNote());

        $migration->down();
        $migration->down();
        $this->assertSame([], $this->tablesWithNote());

        $migration->up();
        $this->assertSame(array_keys(self::COLUMNS), $this->tablesWithNote());
    }

    /** One table done and the rest not is what a run that failed partway leaves, either way. */
    public function test_a_run_cut_off_partway_resumes_in_either_direction(): void
    {
        $migration = $this->migration();
        $migration->down();
        Schema::table('friend_requests', fn (Blueprint $t) => $t->text('note')->nullable());

        $migration->up();
        $this->assertSame(array_keys(self::COLUMNS), $this->tablesWithNote());

        Schema::table('friend_requests', fn (Blueprint $t) => $t->dropColumn('note'));
        $migration->down();
        $this->assertSame([], $this->tablesWithNote());

        $migration->up();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_12_000002_add_notes_to_pending_requests.php');
    }

    /** @return list<string> */
    private function tablesWithNote(): array
    {
        return array_keys(array_filter(self::COLUMNS, fn (string $column, string $table) => Schema::hasColumn($table, $column), ARRAY_FILTER_USE_BOTH));
    }
}
