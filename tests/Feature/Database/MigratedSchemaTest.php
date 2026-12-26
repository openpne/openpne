<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Member;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesFromACopy;
use Tests\Support\MigratedSchema;
use Tests\TestCase;

/** What the other tests on MySQL and MariaDB begin with, whatever the one before them did. */
class MigratedSchemaTest extends TestCase
{
    use MigratesFromACopy;

    protected function setUp(): void
    {
        $this->skipBeforeBootUnlessOn(['mysql', 'mariadb'], 'SQLite is given a file of its own.');

        parent::setUp();
    }

    public function test_what_a_test_did_to_the_tables_and_rows_is_put_back(): void
    {
        $before = $this->whole();
        $this->assertNotSame('[]', $before['migrations'][1]);
        $this->assertNotSame('[]', $before['site_reactions'][1]);

        Member::factory()->create();
        DB::table('site_reactions')->limit(1)->delete();
        DB::table('migrations')->limit(1)->delete();
        DB::table('cache')->insert(['key' => 'left', 'value' => 'x', 'expiration' => 1]);
        Schema::table('members', fn (Blueprint $table) => $table->dropColumn('name'));
        Schema::drop('member_images');
        Schema::create('left_over', fn (Blueprint $table) => $table->foreignId('member_id')->constrained());
        $this->assertNotSame($before, $this->whole());

        RefreshDatabaseState::$migrated = false;
        $this->migrateServerOnce();

        $this->assertSame($before, $this->whole());
        $this->assertSame(1, (int) DB::scalar('SELECT @@FOREIGN_KEY_CHECKS'));
    }

    /** @return array<string, array{string, string}> */
    private function whole(): array
    {
        $whole = [];
        foreach (MigratedSchema::tablesOf(DB::connection()->getPdo()) as $table => $create) {
            $whole[$table] = [$create, DB::table($table)->get()->toJson()];
        }
        ksort($whole);

        return $whole;
    }
}
