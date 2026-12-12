<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotificationsUnreadIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const WITH_TYPE = 'notifications_notifiable_unread_type_index';

    private const WITHOUT_TYPE = 'notifications_notifiable_read_at_index';

    public function test_it_round_trips_and_a_second_run_changes_nothing(): void
    {
        $migration = $this->migration();
        $this->assertSame([self::WITH_TYPE], $this->unreadIndexes());

        $migration->up();
        $this->assertSame([self::WITH_TYPE], $this->unreadIndexes());

        $migration->down();
        $migration->down();
        $this->assertSame([self::WITHOUT_TYPE], $this->unreadIndexes());

        $migration->up();
        $this->assertSame([self::WITH_TYPE], $this->unreadIndexes());
    }

    /** Both indexes standing is what a run that failed between its two statements leaves, either way. */
    public function test_a_run_cut_off_between_its_statements_resumes_in_either_direction(): void
    {
        $migration = $this->migration();
        $this->addWithoutType();

        $migration->up();
        $this->assertSame([self::WITH_TYPE], $this->unreadIndexes());

        $this->addWithoutType();
        $migration->down();
        $this->assertSame([self::WITHOUT_TYPE], $this->unreadIndexes());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_12_000001_add_type_to_notifications_unread_index.php');
    }

    private function addWithoutType(): void
    {
        Schema::table('notifications', fn (Blueprint $table) => $table->index(['notifiable_type', 'notifiable_id', 'read_at'], self::WITHOUT_TYPE));
    }

    /** @return list<string> */
    private function unreadIndexes(): array
    {
        $names = array_map(fn (array $index): string => $index['name'], Schema::getIndexes('notifications'));
        $names = array_values(array_intersect($names, [self::WITH_TYPE, self::WITHOUT_TYPE]));
        sort($names);

        return $names;
    }
}
