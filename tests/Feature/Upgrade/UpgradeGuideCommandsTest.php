<?php

namespace Tests\Feature\Upgrade;

use App\Models\Diary;
use App\Models\Member;
use App\Upgrade\SourceSchema;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Runs the console blocks of docs/upgrading-from-openpne3.md, as printed and in the order printed, against
 * a small site on the whole OpenPNE 3 schema: a renamed command or option, or a step that only works
 * alone, fails here instead of on the reader's server. OTHER_LAYOUT and commands in the prose are not run.
 */
class UpgradeGuideCommandsTest extends TestCase
{
    // The run drops and rewires file_bin, which a truncating reset cannot undo.
    use DatabaseMigrations;

    private const GUIDE = 'docs/upgrading-from-openpne3.md';

    /** Printed for the layout where OpenPNE 3 stays in a database of its own; this site is restored into the app's. */
    private const OTHER_LAYOUT = ['openpne:upgrade-from-3 --dry-run --source-database=openpne3'];

    /** The run the guide has to lead through. Anything else it prints is run too. */
    private const REQUIRED = [
        'openpne:upgrade-from-3 --dry-run',
        'openpne:upgrade-from-3',
        'openpne:admin:grant you@example.com',
        'openpne:upgrade-status',
        'openpne:verify-upgrade',
    ];

    private const NOW = '2018-03-04 12:34:56';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The upgrade runs on MySQL only.');
        }

        $this->dropSource();
        $this->restoreSource();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->dropSource();
        }

        parent::tearDown();
    }

    public function test_the_commands_in_the_guide_take_a_site_through_the_upgrade(): void
    {
        Mail::fake();
        Storage::fake('public');
        $commands = $this->guideCommands();

        $this->assertSame(self::REQUIRED, array_values(array_unique(array_intersect(array_column($commands, 'command'), self::REQUIRED))), 'The guide no longer prints the main run in order.');

        foreach ($commands as ['command' => $command, 'grep' => $grep]) {
            $exit = Artisan::call($command);
            $output = Artisan::output();

            $this->assertSame(0, $exit, "`php artisan {$command}` failed:\n{$output}");
            if ($grep !== null) {
                $this->assertStringContainsString($grep, $output, "The guide greps `php artisan {$command}` for a text it does not print.");
            }
        }

        $this->assertSame('Hanako', Member::findOrFail(1)->name);
        $this->assertSame('First diary', Diary::findOrFail(1)->title);
        $this->assertStringStartsWith("\x89PNG", DB::table('file_bin')->where('file_id', 1)->value('bin'));
        $this->assertDatabaseHas('files', ['id' => 1]);
    }

    /** @return list<array{command: string, grep: string|null}> the artisan lines of every console block, and the text one is piped to grep for */
    private function guideCommands(): array
    {
        preg_match_all('/^```console\n(.*?)^```$/ms', (string) file_get_contents(base_path(self::GUIDE)), $blocks);
        preg_match_all("/^\\$ php artisan ([^|\n]+?)(?: \\| grep '([^']+)')?$/m", implode('', $blocks[1]), $lines, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $printed = preg_match_all('/^\$ .*\bartisan\b/m', implode('', $blocks[1]));

        $this->assertCount($printed, $lines, 'A command line of the guide has a shape this test does not read.');
        $commands = array_map(fn (array $line): array => ['command' => $line[1], 'grep' => $line[2]], $lines);
        $this->assertSame([], array_diff(self::OTHER_LAYOUT, array_column($commands, 'command')), 'OTHER_LAYOUT names a command the guide no longer prints.');

        return array_values(array_filter($commands, fn (array $line): bool => ! in_array($line['command'], self::OTHER_LAYOUT, true)));
    }

    private function restoreSource(): void
    {
        // A dump carries DROP TABLE lines, and file_bin is the one table both versions have.
        $this->withoutForeignKeyChecks(function (): void {
            DB::statement('DROP TABLE IF EXISTS `file_bin`');
            foreach (SourceSchema::default()->tables() as $table) {
                DB::statement(SourceSchema::default()->createStatement($table));
            }
        });

        $stamps = ['created_at' => self::NOW, 'updated_at' => self::NOW];
        DB::table('member')->insert(['id' => 1, 'name' => 'Hanako', 'is_active' => 1, ...$stamps]);
        DB::table('member_config')->insert([
            'member_id' => 1, 'name' => 'pc_address', 'value' => 'you@example.com',
            'name_value_hash' => md5('pc_address,you@example.com'), ...$stamps,
        ]);
        $png = UploadedFile::fake()->image('a.png', 8, 8)->getContent();
        DB::table('file')->insert(['id' => 1, 'name' => 'm_1_abc_png', 'type' => 'image/png', 'filesize' => strlen($png), 'original_filename' => 'a.png', ...$stamps]);
        DB::table('file_bin')->insert(['file_id' => 1, 'bin' => $png, ...$stamps]);
        DB::table('member_image')->insert(['member_id' => 1, 'file_id' => 1, 'is_primary' => 1, ...$stamps]);
        DB::table('diary')->insert(['id' => 1, 'member_id' => 1, 'title' => 'First diary', 'body' => 'Hello', ...$stamps]);
    }

    private function dropSource(): void
    {
        // file_bin goes with the app's tables: DatabaseMigrations starts the next test from migrate:fresh.
        $this->withoutForeignKeyChecks(function (): void {
            foreach (array_diff(SourceSchema::default()->tables(), ['file_bin']) as $table) {
                DB::statement("DROP TABLE IF EXISTS `{$table}`");
            }
        });
    }

    private function withoutForeignKeyChecks(callable $work): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $work();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
