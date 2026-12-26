<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Console\Commands\SetupCommand;
use App\Models\Member;
use App\Models\MemberCover;
use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\StepRegistry;
use App\Upgrade\Steps\FriendFeatureUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\GroupEventPluginFeatureUpgrade;
use App\Upgrade\Steps\MemberBlockUpgrade;
use App\Upgrade\Steps\MemberUpgrade;
use App\Upgrade\Steps\NavigationUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use Database\Seeders\NavigationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Driver-agnostic runner/command behavior; the INSERT...SELECT execution is covered on the MySQL
 * lane.
 */
class UpgradeRunnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_command_requires_mysql(): void
    {
        // Asserts the non-MySQL guard, so it only applies off the mysql lane.
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->markTestSkipped('The driver guard only fires on a non-MySQL connection.');
        }

        $this->artisan('openpne:upgrade-from-3')
            ->expectsOutputToContain('requires MySQL')
            ->assertFailed();
    }

    public function test_an_invalid_source_prefix_is_rejected(): void
    {
        $this->artisan('openpne:upgrade-from-3', ['--source-prefix' => 'bad-prefix!'])
            ->expectsOutputToContain('--source-prefix must match')
            ->assertFailed();
    }

    public function test_an_invalid_source_database_is_rejected(): void
    {
        $this->artisan('openpne:upgrade-from-3', ['--source-database' => 'bad db'])
            ->expectsOutputToContain('--source-database must match')
            ->assertFailed();
    }

    public function test_a_hyphenated_source_database_passes_option_validation(): void
    {
        // Shared hosting names databases like `account-openpne_op3`; the driver guard is the next gate.
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->markTestSkipped('On MySQL the run continues into the preflight; FileBinMigrationTest covers the hyphenated name there.');
        }

        $this->artisan('openpne:upgrade-from-3', ['--source-database' => 'account-openpne_op3'])
            ->doesntExpectOutputToContain('--source-database must match')
            ->expectsOutputToContain('requires MySQL')
            ->assertFailed();
    }

    public function test_the_guards_still_print_the_json_report(): void
    {
        $cases = [['--source-prefix' => 'bad-prefix!'], ['--source-database' => 'bad db'], ['--processes' => '0'], ['--processes' => 'all']];
        if (DB::connection()->getDriverName() !== 'mysql') {
            $cases[] = [];
        }

        foreach ($cases as $parameters) {
            $exit = Artisan::call('openpne:upgrade-from-3', $parameters + ['--json' => true]);
            $output = Artisan::output();
            $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(1, $exit);
            $this->assertSame('precheck_error', $report['outcome']);
            $this->assertNotNull($report['finished_at']);
            $this->assertCount(1, $report['errors']);
            $this->assertSame([], $report['steps']);
            $this->assertStringStartsWith('{', trim($output), 'nothing but the JSON document');
        }
    }

    public function test_quiet_mode_still_prints_the_json_report(): void
    {
        $exit = Artisan::call('openpne:upgrade-from-3', ['--source-prefix' => 'bad-prefix!', '--json' => true, '-q' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertSame('precheck_error', $report['outcome']);
    }

    public function test_a_misconfigured_connection_is_reported_and_still_yields_json(): void
    {
        Exceptions::fake();
        $default = config('database.default');
        config(['database.default' => 'bogus']);

        try {
            $exit = Artisan::call('openpne:upgrade-from-3', ['--json' => true]);
            $output = Artisan::output();
        } finally {
            config(['database.default' => $default]);
        }

        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        Exceptions::assertReported(InvalidArgumentException::class);
        $this->assertSame('failed_at_step', $report['outcome']);
        $this->assertSame('run', $report['failed_step']);
        $this->assertNull($report['site']);
        $this->assertNotNull($report['finished_at']);
        $this->assertStringContainsString('[bogus]', $report['steps'][0]['error']);
    }

    public function test_upgrade_state_round_trips_metadata_and_casts(): void
    {
        $state = UpgradeState::create([
            'step_key' => 'FileUpgrade',
            'status' => UpgradeState::STATUS_COMPLETED,
            'rows_affected' => 42,
            'metadata' => ['max_file_id' => 1000],
        ]);

        $fresh = $state->fresh();

        $this->assertSame(['max_file_id' => 1000], $fresh->metadata);
        $this->assertSame(42, $fresh->rows_affected);
        $this->assertSame(UpgradeState::STATUS_COMPLETED, $fresh->status);
    }

    public function test_a_fresh_state_is_stamped_with_this_versions_naming_epoch(): void
    {
        $runner = new UpgradeRunner(new InsertSelectCompiler, []);

        $this->assertTrue($runner->claimNamingEpoch());
        $metadata = UpgradeState::query()->where('step_key', 'naming_epoch')->value('metadata');
        $this->assertSame(UpgradeRunner::NAMING_EPOCH, $metadata['epoch']);
        $this->assertSame($runner->manifest()->hash(), $metadata['manifest']['hash']);

        // Claiming again on the state this version wrote is the resume case, and passes.
        $this->assertTrue($runner->claimNamingEpoch());
    }

    public function test_state_from_another_naming_epoch_aborts_the_run(): void
    {
        UpgradeState::create([
            'step_key' => 'naming_epoch',
            'status' => UpgradeState::STATUS_COMPLETED,
            'metadata' => ['epoch' => UpgradeRunner::NAMING_EPOCH - 1],
        ]);

        $lines = [];
        $ok = (new UpgradeRunner(new InsertSelectCompiler, []))->claimNamingEpoch(new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $this->assertFalse($ok);
        $this->assertStringContainsString('--force-restart', implode("\n", $lines));
    }

    public function test_a_marker_without_a_readable_epoch_aborts_too(): void
    {
        UpgradeState::create(['step_key' => 'naming_epoch', 'status' => UpgradeState::STATUS_COMPLETED]);

        $this->assertFalse((new UpgradeRunner(new InsertSelectCompiler, []))->claimNamingEpoch());
    }

    public function test_a_reset_clears_the_marker_so_the_next_run_can_claim_it(): void
    {
        $runner = new UpgradeRunner(new InsertSelectCompiler, []);
        UpgradeState::create([
            'step_key' => 'naming_epoch',
            'status' => UpgradeState::STATUS_COMPLETED,
            'metadata' => ['epoch' => UpgradeRunner::NAMING_EPOCH - 1],
        ]);
        $this->assertFalse($runner->claimNamingEpoch());

        $runner->reset();

        $this->assertTrue($runner->claimNamingEpoch());
    }

    public function test_a_reset_keeps_the_mark_of_a_site_that_held_administrators(): void
    {
        DB::table('sns_settings')->insert([
            ['key' => SetupCommand::ADMIN_USERS_DROPPED_KEY, 'value' => '2026-12-07T00:00:00Z'],
            ['key' => 'sns_name', 'value' => 'Before'],
        ]);

        (new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]))->reset();

        $this->assertSame([SetupCommand::ADMIN_USERS_DROPPED_KEY], DB::table('sns_settings')->pluck('key')->all());
        $this->assertTrue(SetupCommand::holdsSiteIn(DB::connection()));
    }

    public function test_a_reset_leaves_no_registration_link_from_the_site_it_overwrites(): void
    {
        $this->artisan('openpne:admin:invite', ['email' => 'admin@example.com'])->assertSuccessful();
        $this->assertDatabaseCount('registration_tokens', 1);

        (new UpgradeRunner(new InsertSelectCompiler, [new NavigationUpgrade]))->reset();

        $this->assertDatabaseCount('admin_role_invites', 0);
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_a_reset_refuses_a_session_store_it_cannot_empty_before_anything_changes(): void
    {
        config(['session.driver' => 'file']);
        $member = Member::factory()->create();
        $this->artisan('openpne:admin:invite', ['email' => 'admin@example.com'])->assertSuccessful();

        try {
            (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->reset();
            $this->fail('the reset went ahead with sessions it cannot sign out');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SESSION_DRIVER=database', $e->getMessage());
        }

        $this->assertModelExists($member);
        $this->assertDatabaseCount('admin_role_invites', 1);
    }

    public function test_a_session_store_the_reset_cannot_empty_stops_it_before_the_targets(): void
    {
        config([
            'database.connections.session_store' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'session.driver' => 'database',
            'session.connection' => 'session_store',
        ]);
        $member = Member::factory()->create();
        $this->artisan('openpne:admin:invite', ['email' => 'admin@example.com'])->assertSuccessful();
        UpgradeState::create(['step_key' => 'member', 'status' => UpgradeState::STATUS_COMPLETED]);

        try {
            (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->reset();
            $this->fail('the reset emptied a session table that does not exist');
        } catch (QueryException) {
        }

        $this->assertModelExists($member);
        $this->assertDatabaseCount('admin_role_invites', 1);
        $this->assertDatabaseCount('openpne4_upgrade_state', 1);
    }

    public function test_a_sign_in_while_the_reset_runs_is_signed_out_too(): void
    {
        config(['session.driver' => 'database']);
        $member = Member::factory()->create();
        $signedIn = false;
        DB::listen(function ($query) use ($member, &$signedIn): void {
            if (! $signedIn && preg_match('/^delete from [`"]members[`"]$/', $query->sql) === 1) {
                $signedIn = true;
                DB::table((string) config('session.table'))->insert(['id' => 'late', 'user_id' => $member->getKey(), 'payload' => '', 'last_activity' => time()]);
            }
        });

        (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->reset();

        $this->assertTrue($signedIn);
        $this->assertDatabaseCount((string) config('session.table'), 0);
    }

    public function test_a_reset_that_replaces_the_members_leaves_nothing_bound_to_their_ids(): void
    {
        // On a connection of its own, as session.connection may put the store.
        config([
            'database.connections.session_store' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'session.driver' => 'database',
            'session.connection' => 'session_store',
        ]);
        $sessions = DB::connection('session_store');
        $sessions->statement('create table '.config('session.table').' (id varchar primary key, user_id integer, payload text, last_activity integer)');

        $member = Member::factory()->create();
        $id = $member->getKey();
        $member->passkeys()->create(['name' => 'a', 'credential_id' => 'AbC', 'credential' => []]);
        $member->createToken('mcp');
        DB::table('email_change_requests')->insert(['member_id' => $id, 'new_email' => 'new@example.com', 'token' => 'change', 'created_at' => now()]);
        DB::table('oauth_access_tokens')->insert(['id' => 'access', 'user_id' => $id, 'client_id' => 'client', 'revoked' => false]);
        DB::table('oauth_refresh_tokens')->insert(['id' => 'refresh', 'access_token_id' => 'access', 'revoked' => false]);
        DB::table('oauth_auth_codes')->insert(['id' => 'code', 'user_id' => $id, 'client_id' => 'client', 'revoked' => false]);
        DB::table('oauth_device_codes')->insert(['id' => 'device', 'user_id' => $id, 'client_id' => 'client', 'user_code' => 'U', 'scopes' => '[]', 'revoked' => false]);
        DB::table('notifications')->insert(['id' => 'n', 'type' => 'x', 'notifiable_type' => $member->getMorphClass(), 'notifiable_id' => $id, 'data' => '{}']);
        DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'pw', 'created_at' => now()]);
        $sessions->table((string) config('session.table'))->insert(['id' => 'session', 'user_id' => $id, 'payload' => '', 'last_activity' => time()]);
        $member->updatePushSubscription('https://push.example.test/endpoint');
        MemberCover::factory()->create(['member_id' => $id]);
        $issue = DB::table('home_issues')->insertGetId(['number' => 1, 'issue_date' => '2026-11-01', 'window_start' => now(), 'published_at' => now()]);
        DB::table('home_issue_items')->insert(['home_issue_id' => $issue, 'section' => 'diaries', 'rank' => 1, 'source_type' => 'diary', 'source_id' => 1, 'score' => 1, 'stats' => '{}']);

        DB::table('on_this_day_omissions')->insert(['source_type' => 'diary', 'source_id' => 1]);
        $poll = DB::table('polls')->insertGetId(['pollable_type' => 'diary', 'pollable_id' => 1, 'question' => 'q', 'is_multiple' => false, 'shows_names' => true]);
        $option = DB::table('poll_options')->insertGetId(['poll_id' => $poll, 'number' => 1, 'label' => 'a']);
        DB::table('poll_votes')->insert(['poll_id' => $poll, 'poll_option_id' => $option, 'member_id' => $id, 'created_at' => now()]);

        foreach (['passkeys', 'push_subscriptions', 'home_issues'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }

        (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->reset();

        $seeded = ['passkeys', 'personal_access_tokens', 'email_change_requests', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes', 'oauth_device_codes', 'notifications', 'password_reset_tokens', 'push_subscriptions', 'home_issues', 'home_issue_items', 'on_this_day_omissions', 'member_covers', 'polls', 'poll_options', 'poll_votes'];
        foreach ($seeded as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(0, $sessions->table((string) config('session.table'))->count());
    }

    public function test_every_table_naming_a_member_by_id_is_cleared_by_a_reset_that_replaces_the_members(): void
    {
        $targets = (new UpgradeRunner(new InsertSelectCompiler))->targetTables();
        // Holding an id nothing reads: an OAuth client's owner, which dynamic registration leaves empty.
        $inert = ['oauth_clients'];
        $cleared = [(string) config('session.table'), 'registration_tokens', 'home_issue_items', 'on_this_day_omissions', ...UpgradeRunner::MEMBER_OWNED_TABLES, ...$inert];
        $missed = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (in_array($table, $targets, true) || in_array($table, $cleared, true)) {
                continue;
            }
            $guarded = collect(Schema::getForeignKeys($table))
                ->filter(fn (array $fk) => in_array($fk['foreign_table'], $targets, true))
                ->flatMap(fn (array $fk) => $fk['columns'])
                ->all();
            $columns = Schema::getColumnListing($table);
            foreach ($columns as $column) {
                $morph = str_ends_with($column, '_id') && in_array(substr($column, 0, -3).'_type', $columns, true);
                if (($morph || preg_match('/(^|_)(member|user|notifiable|tokenable|owner)_id$/', $column) === 1) && ! in_array($column, $guarded, true)) {
                    $missed[] = "{$table}.{$column}";
                }
            }
        }

        $this->assertSame([], $missed);
    }

    public function test_every_foreign_key_onto_an_upgrade_target_has_a_delete_rule_a_reset_applies(): void
    {
        $targets = (new UpgradeRunner(new InsertSelectCompiler))->targetTables();
        $unapplied = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (in_array($table, $targets, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                $dropped = $table === 'file_bin' && $fk['foreign_table'] === 'files';
                if (in_array($fk['foreign_table'], $targets, true) && ! $dropped && ! in_array($fk['on_delete'], ['cascade', 'set null'], true)) {
                    $unapplied[] = "{$table}.".implode(',', $fk['columns'])." {$fk['on_delete']}";
                }
            }
        }

        $this->assertSame([], $unapplied);
    }

    public function test_a_pending_administrator_invite_refuses_a_fresh_run_and_yields_to_a_restart(): void
    {
        $this->artisan('openpne:admin:invite', ['email' => 'admin@example.com'])->assertSuccessful();
        $runner = new UpgradeRunner(new InsertSelectCompiler, [new NavigationUpgrade]);
        $lines = [];
        $collect = function (string $line) use (&$lines): void {
            $lines[] = $line;
        };

        $report = new RunReport($collect, dryRun: true);
        $this->assertFalse($runner->run(new RunOptions(dryRun: true), report: $report));
        $this->assertSame(RunReport::OUTCOME_PRECHECK_ERROR, $report->outcome());
        $this->assertStringContainsString(UpgradeRunner::PENDING_ADMIN_INVITE_MESSAGE, implode("\n", $lines));

        $lines = [];
        $runner->run(new RunOptions(dryRun: true, forceRestart: true), report: new RunReport($collect, dryRun: true));
        $this->assertStringNotContainsString(UpgradeRunner::PENDING_ADMIN_INVITE_MESSAGE, implode("\n", $lines));
    }

    public function test_checkpoints_without_a_marker_are_refused_as_legacy_state(): void
    {
        // The exact state the guard exists for: a run interrupted before the marker was introduced
        // has step rows under the old names and nothing else.
        UpgradeState::create(['step_key' => 'MessageUpgrade', 'status' => UpgradeState::STATUS_COMPLETED]);

        $lines = [];
        $ok = (new UpgradeRunner(new InsertSelectCompiler, []))->claimNamingEpoch(new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $this->assertFalse($ok);
        $this->assertStringContainsString('--force-restart', implode("\n", $lines));
        // Refusal must not adopt the state: no marker row may appear.
        $this->assertFalse(UpgradeState::query()->where('step_key', 'naming_epoch')->exists());
    }

    public function test_a_dry_run_checks_the_epoch_without_writing_the_marker(): void
    {
        $runner = new UpgradeRunner(new InsertSelectCompiler, []);

        $this->assertTrue($runner->claimNamingEpoch(dryRun: true));
        $this->assertFalse(UpgradeState::query()->where('step_key', 'naming_epoch')->exists());

        UpgradeState::create(['step_key' => 'MessageUpgrade', 'status' => UpgradeState::STATUS_COMPLETED]);

        $this->assertFalse($runner->claimNamingEpoch(dryRun: true));
        $this->assertFalse(UpgradeState::query()->where('step_key', 'naming_epoch')->exists());
    }

    public function test_the_epoch_marker_is_not_walked_as_a_step(): void
    {
        // step_key doubles as the marker's row key, so a registry that ever produced this basename
        // would collide with it.
        $this->assertNotContains('naming_epoch', array_map(
            static fn (object $step): string => class_basename($step),
            StepRegistry::all(),
        ));
    }

    public function test_a_seeded_target_refuses_a_fresh_run_before_the_source_is_read(): void
    {
        $this->seed(NavigationSeeder::class);
        $runner = new UpgradeRunner(new InsertSelectCompiler, [new NavigationUpgrade, new MemberUpgrade]);

        $lines = [];
        $report = new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, dryRun: true);
        $ok = $runner->run(new RunOptions(dryRun: true), report: $report);

        $this->assertFalse($ok);
        $this->assertSame(RunReport::OUTCOME_PRECHECK_ERROR, $report->outcome());
        $this->assertStringContainsString('`navigations` already holds rows', implode("\n", $lines));
        // The source preflight names a missing source table; it did not get to run.
        $this->assertStringNotContainsString('source table', implode("\n", $lines));
    }

    public function test_the_installed_target_check_sees_only_this_runs_targets_and_yields_to_a_restart(): void
    {
        $this->seed(NavigationSeeder::class);

        $this->assertSame(['navigations'], (new UpgradeRunner(new InsertSelectCompiler, [new NavigationUpgrade]))->installedTargetTables());
        $this->assertSame([], (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->installedTargetTables());
        Member::factory()->create();
        $this->assertSame(['members'], (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->installedTargetTables());

        // --force-restart empties the targets after the source preflight, so it must not be refused here.
        $lines = [];
        $report = new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, dryRun: true);
        (new UpgradeRunner(new InsertSelectCompiler, [new NavigationUpgrade]))->run(new RunOptions(dryRun: true, forceRestart: true), report: $report);

        $this->assertStringNotContainsString('already holds rows', implode("\n", $lines));
    }

    public function test_target_tables_are_distinct_in_reverse_run_order(): void
    {
        // The FK-safe delete order for --force-restart: a pure function over the step list (no DB).
        $runner = new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade, new FriendshipUpgrade, new MemberBlockUpgrade]);

        $this->assertSame(['member_blocks', 'friendships', 'members'], $runner->targetTables());
    }

    public function test_a_target_table_several_steps_share_is_reset_once(): void
    {
        // The sns_settings steps all write one table; --force-restart clears it once, not per step.
        $runner = new UpgradeRunner(new InsertSelectCompiler, [
            new SnsSettingUpgrade, new PluginFeatureUpgrade, new GroupEventPluginFeatureUpgrade, new FriendFeatureUpgrade,
        ]);

        $this->assertSame(['sns_settings'], $runner->targetTables());
    }
}
