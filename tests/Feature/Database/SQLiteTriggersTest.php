<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Each case has its own SQLite connection, so it holds on every CI lane; `probe` refuses the label 'bad' by two triggers. */
class SQLiteTriggersTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::purge('triggers');

        parent::tearDown();
    }

    /** @return array<string, array{string, string, Closure(Blueprint): void}> table prefix, name given, change */
    public static function rebuilds(): array
    {
        $change = fn (Blueprint $table) => $table->string('note')->nullable(false)->default('')->change();

        return [
            'change()' => ['', 'probe', $change],
            'a schema-qualified name' => ['', 'main.probe', $change],
            'another letter case' => ['', 'PROBE', $change],
            'a table prefix' => ['pre_', 'probe', $change],
            'a foreign key added' => ['', 'probe', fn (Blueprint $table) => $table->foreignId('parent_id')->nullable()->constrained('probe')],
            'a dropped column' => ['', 'probe', fn (Blueprint $table) => $table->dropColumn('note')],
        ];
    }

    /** @param  Closure(Blueprint): void  $change */
    #[DataProvider('rebuilds')]
    public function test_a_rebuild_keeps_the_triggers(string $prefix, string $name, Closure $change): void
    {
        $this->connect($prefix);

        Schema::connection('triggers')->table($name, $change);

        $this->assertBadRefused('probe');
    }

    public function test_a_statement_failing_after_the_rebuild_keeps_them(): void
    {
        $this->connect();
        $this->db()->table('probe')->insert(['label' => 'kept']);

        try {
            Schema::connection('triggers')->table('probe', fn (Blueprint $table) => $table->string('note')->nullable()->unique()->change());
            $this->fail('expected the unique index to fail');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE', $e->getMessage());
        }

        $this->assertBadRefused('probe');
    }

    public function test_a_rename_alone_keeps_them_and_one_with_a_rebuild_is_refused_untouched(): void
    {
        $this->connect();

        $this->assertRefused('of its own', fn () => Schema::connection('triggers')->table('probe', function (Blueprint $table) {
            $table->string('note')->default('')->change();
            $table->rename('renamed');
        }));
        $this->assertRefused('of its own', fn () => Schema::connection('triggers')->table('probe', function (Blueprint $table) {
            $table->renameColumn('label', 'title');
            $table->string('note')->nullable()->change();
        }));
        $this->assertBadRefused('probe');

        Schema::connection('triggers')->rename('probe', 'renamed');
        $this->assertBadRefused('renamed');
    }

    public function test_a_rebuild_that_would_reach_the_referring_rows_is_refused(): void
    {
        $this->connect();
        Schema::connection('triggers')->create('children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('probe_id')->constrained('probe')->cascadeOnDelete();
        });
        $this->db()->table('children')->insert(['probe_id' => 1]);
        $rebuild = fn () => Schema::connection('triggers')->table('probe', fn (Blueprint $table) => $table->string('note')->default('')->change());

        $this->assertRefused('before the transaction opens', fn () => $this->db()->transaction($rebuild));
        $this->assertSame(1, $this->db()->table('children')->count());

        // A table nothing refers to, and a change that rebuilds nothing, go ahead.
        $this->db()->transaction(fn () => Schema::connection('triggers')->table('children', fn (Blueprint $table) => $table->integer('probe_id')->change()));
        $this->db()->transaction(fn () => Schema::connection('triggers')->table('probe', fn (Blueprint $table) => $table->string('more')->nullable()));

        Schema::connection('triggers')->disableForeignKeyConstraints();
        $this->db()->transaction($rebuild);
        $this->assertSame(1, $this->db()->table('children')->count());
        $this->assertBadRefused('probe');
    }

    public function test_a_self_reference_counts_as_a_referring_row(): void
    {
        $this->connect();
        $refer = fn () => Schema::connection('triggers')->table('probe', fn (Blueprint $table) => $table->foreignId('parent_id')->nullable()->constrained('probe')->cascadeOnDelete());

        $this->assertRefused('before the transaction opens', fn () => $this->db()->transaction($refer));
        $refer();
        $this->db()->table('probe')->insert(['label' => 'child', 'parent_id' => 1]);

        $this->assertRefused('before the transaction opens', fn () => $this->db()->transaction(
            fn () => Schema::connection('triggers')->table('probe', fn (Blueprint $table) => $table->string('note')->nullable()->change()),
        ));
        $this->assertSame(2, $this->db()->table('probe')->count());
    }

    public function test_tables_whose_triggers_name_each_other_are_rebuilt(): void
    {
        $this->connect();
        Schema::connection('triggers')->create('log', function (Blueprint $table) {
            $table->id();
            $table->string('label');
        });
        $this->db()->unprepared('CREATE TRIGGER probe_log AFTER INSERT ON probe BEGIN INSERT INTO log (label) VALUES (NEW.label); END');
        $this->db()->unprepared('CREATE TRIGGER log_probe AFTER DELETE ON log BEGIN DELETE FROM probe WHERE label = OLD.label; END');

        foreach (['probe', 'log'] as $name) {
            Schema::connection('triggers')->table($name, fn (Blueprint $table) => $table->string('label', 100)->change());
        }

        $this->db()->table('probe')->insert(['label' => 'new']);
        $this->assertSame(1, $this->db()->table('log')->count());
        $this->db()->table('log')->delete();
        $this->assertSame(['kept'], $this->db()->table('probe')->pluck('label')->all());
        $this->assertSame(0, (int) $this->db()->scalar('PRAGMA legacy_alter_table'));
        $this->assertBadRefused('probe');
    }

    private function connect(string $prefix = ''): void
    {
        config(['database.connections.triggers' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => $prefix, 'foreign_key_constraints' => true]]);
        DB::purge('triggers');

        Schema::connection('triggers')->create('probe', function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->string('note')->default('');
        });
        foreach (['insert', 'update'] as $event) {
            $this->db()->unprepared("CREATE TRIGGER probe_{$event} BEFORE {$event} ON {$prefix}probe FOR EACH ROW WHEN NEW.label = 'bad' BEGIN SELECT RAISE(ABORT, 'refused'); END");
        }
        $this->db()->table('probe')->insert(['label' => 'kept']);
    }

    private function assertBadRefused(string $table): void
    {
        foreach ([
            fn () => $this->db()->table($table)->insert(['label' => 'bad']),
            fn () => $this->db()->table($table)->update(['label' => 'bad']),
        ] as $write) {
            try {
                $write();
                $this->fail('a trigger is gone');
            } catch (QueryException $e) {
                $this->assertStringContainsString('refused', $e->getMessage());
            }
        }
    }

    private function assertRefused(string $message, callable $run): void
    {
        try {
            $run();
            $this->fail('the rebuild went ahead');
        } catch (LogicException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function db(): Connection
    {
        return DB::connection('triggers');
    }
}
