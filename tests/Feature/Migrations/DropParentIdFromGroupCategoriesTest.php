<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\Group;
use App\Models\GroupCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DatabaseMigrations rather than RefreshDatabase: the migration's DDL commits on MySQL, and the next
 * test needs the stock schema back.
 */
class DropParentIdFromGroupCategoriesTest extends TestCase
{
    use DatabaseMigrations;

    /** SQLite rebuilds the table, whose drop would otherwise clear the category of every group. */
    public function test_the_column_goes_and_every_category_and_its_groups_stay(): void
    {
        $migration = $this->migration();
        $migration->down();
        $parent = GroupCategory::factory()->create(['name' => 'Sports']);
        $child = GroupCategory::factory()->create(['name' => 'Tennis']);
        DB::table('group_categories')->where('id', $child->getKey())->update(['parent_id' => $parent->getKey()]);
        $group = Group::factory()->create(['group_category_id' => $child->getKey()]);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('group_categories', 'parent_id'));
        $this->assertSame(['Sports', 'Tennis'], DB::table('group_categories')->orderBy('id')->pluck('name')->all());
        $this->assertSame($child->getKey(), $group->fresh()?->group_category_id);
        $this->assertSame([], Schema::getForeignKeys('group_categories'));

        $child->delete();
        $this->assertNull($group->fresh()?->group_category_id);
    }

    public function test_a_run_that_stopped_halfway_resumes_either_way(): void
    {
        $migration = $this->migration();

        $migration->up();
        $this->assertFalse(Schema::hasColumn('group_categories', 'parent_id'));

        Schema::table('group_categories', fn (Blueprint $table) => $table->foreignId('parent_id')->nullable());
        $migration->down();
        $this->assertSame([['parent_id']], array_column(Schema::getForeignKeys('group_categories'), 'columns'));

        Schema::table('group_categories', fn (Blueprint $table) => $table->dropForeign(['parent_id']));
        $migration->up();
        $this->assertFalse(Schema::hasColumn('group_categories', 'parent_id'));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_25_000001_drop_parent_id_from_group_categories.php');
    }
}
