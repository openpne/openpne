<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Mail\Template\MailTemplateService;
use App\Models\Member;
use App\Models\UpgradeState;
use App\Services\GadgetService;
use App\Services\NavigationService;
use App\Services\SnsSettingService;
use App\Services\TermService;
use App\Upgrade\Column;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Runner\ZeroDatePreflight;
use App\Upgrade\Steps\DiaryUpgrade;
use App\Upgrade\Steps\FriendRequestUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\MemberBlockUpgrade;
use App\Upgrade\UpgradeStep;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * One member_relationship fixture decomposing into the three relation steps, so run order,
 * checkpointing, resume, dry run, force-restart and the not-runnable skip share it; members come
 * from the factory, so the only source table is member_relationship.
 */
class UpgradeRunnerSqlTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    protected function sourceTables(): array
    {
        return ['member', 'member_relationship'];
    }

    public function test_runs_steps_in_order_and_checkpoints_each(): void
    {
        $this->seedGraph();

        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions));

        $this->assertDatabaseCount('friendships', 2);
        $this->assertDatabaseCount('friend_requests', 1);
        $this->assertDatabaseCount('member_blocks', 1);

        foreach (['FriendshipUpgrade', 'FriendRequestUpgrade', 'MemberBlockUpgrade'] as $key) {
            $this->assertDatabaseHas('openpne4_upgrade_state', ['step_key' => $key, 'status' => UpgradeState::STATUS_COMPLETED]);
        }
        $this->assertSame(2, UpgradeState::query()->where('step_key', 'FriendshipUpgrade')->value('rows_affected'));
    }

    public function test_resume_skips_completed_steps(): void
    {
        $this->seedGraph();
        $this->runner($this->relationSteps())->run(new RunOptions);

        // Simulate a crash after Friendship/MemberBlock committed but FriendRequest did not: no
        // completion marker, and the step's checkpoint never written.
        UpgradeState::query()->whereIn('step_key', ['FriendRequestUpgrade', UpgradeRunner::RUN_KEY])->delete();
        DB::table('friend_requests')->delete();

        // Re-running a completed step would PK-collide on verbatim ids, so success proves the
        // completed steps were skipped and only the incomplete one was redone.
        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions));
        $this->assertDatabaseCount('friend_requests', 1);
        $this->assertDatabaseCount('friendships', 2);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->seedGraph();

        $lines = [];
        $ok = $this->runner($this->relationSteps())->run(new RunOptions(dryRun: true), function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertTrue($ok);
        $this->assertStringContainsString('INSERT INTO `friendships`', implode("\n", $lines));
        $this->assertDatabaseCount('friendships', 0);
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_a_zero_date_aborts_before_anything_is_written_on_both_runs(): void
    {
        $member = $this->activeMember();
        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement("SET SESSION sql_mode = ''");
        DB::table('member')->where('id', $member->id)->update(['created_at' => '0000-00-00 00:00:00']);
        DB::statement("SET SESSION sql_mode = '{$mode}'");
        $step = new class extends UpgradeStep
        {
            protected string $source = 'member';

            protected string $target = 'members';

            public function columns(): array
            {
                return ['id' => Column::source('id'), 'name' => Column::source('name'), 'created_at' => Column::source('created_at'), 'updated_at' => Column::source('updated_at')];
            }
        };
        Member::query()->delete();

        foreach ([true, false] as $dryRun) {
            $lines = [];
            $report = new RunReport(function (string $line) use (&$lines): void {
                $lines[] = $line;
            }, false, $dryRun);

            $this->assertFalse($this->runner([$step])->run(new RunOptions(dryRun: $dryRun), null, $report));

            $this->assertContains('ERROR '.ZeroDatePreflight::zeroDateMessage(class_basename($step), 'members', 'created_at', 'member', ['created_at'], false, 1, [$member->id], false), $lines);
            $this->assertSame(RunReport::OUTCOME_PRECHECK_ERROR, $report->jsonSerialize()['outcome']);
            $this->assertDatabaseCount('members', 0);
            $this->assertDatabaseCount('openpne4_upgrade_state', 0);
        }
    }

    public function test_force_restart_clears_targets_and_reruns(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());
        $this->assertTrue($runner->run(new RunOptions));
        $this->assertDatabaseCount('friendships', 2);

        // --force-restart clears the targets + checkpoints inside run() (after the preflight passes),
        // then re-runs without colliding on the verbatim ids it re-inserts.
        $this->assertTrue($runner->run(new RunOptions(forceRestart: true)));
        $this->assertDatabaseCount('friendships', 2);
        $this->assertDatabaseHas('openpne4_upgrade_state', ['step_key' => 'FriendshipUpgrade', 'status' => UpgradeState::STATUS_COMPLETED]);
    }

    public function test_a_restarts_dry_run_plans_the_steps_it_would_run_again(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());
        $this->assertTrue($runner->run(new RunOptions));

        $lines = [];
        $this->assertTrue($runner->run(new RunOptions(dryRun: true, forceRestart: true), function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $this->assertContains('PLAN FriendshipUpgrade:', $lines);
        $this->assertStringNotContainsString('already completed', implode("\n", $lines));
        $this->assertDatabaseCount('friendships', 2);
    }

    public function test_a_not_runnable_step_is_skipped(): void
    {
        $this->seedGraph();

        $pending = new class extends UpgradeStep
        {
            protected string $source = 'member_relationship';

            protected string $target = 'friendships';

            public function columns(): array
            {
                return ['id' => Column::source('id')];
            }

            public function pendingTargets(): array
            {
                return ['unresolved' => 'no source yet'];
            }
        };

        $lines = [];
        $ok = $this->runner([$pending, new FriendshipUpgrade])->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        // The pending step is skipped (never compiled, no LogicException) and the real step still runs.
        $this->assertTrue($ok);
        $this->assertStringContainsString('not runnable', implode("\n", $lines));
        $this->assertDatabaseCount('friendships', 2);
    }

    public function test_a_run_stamps_the_naming_epoch_and_refuses_state_from_another_one(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());
        $this->assertTrue($runner->run(new RunOptions));
        $this->assertSame(UpgradeRunner::NAMING_EPOCH, UpgradeState::query()->where('step_key', 'naming_epoch')->value('metadata')['epoch']);

        // Before completion only: a completed site answers "Completed" whatever the epoch says.
        UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->delete();
        UpgradeState::query()->where('step_key', 'naming_epoch')->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH - 1])]);

        $lines = [];
        $ok = $runner->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertFalse($ok);
        $this->assertStringContainsString('naming epoch', implode("\n", $lines));

        // --force-restart clears the state, so the same command starts over cleanly.
        $this->assertTrue($runner->run(new RunOptions(forceRestart: true)));
    }

    /**
     * @param  callable(): void  $tamper
     * @param  list<UpgradeStep>  $steps
     */
    #[DataProvider('blockedStates')]
    public function test_a_blocked_run_puts_its_reason_in_the_json_errors(callable $tamper, array $steps, string $fragment): void
    {
        $this->seedGraph();
        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions));
        $tamper();
        $runner = $this->runner($steps);
        $this->app->instance(UpgradeRunner::class, $runner);
        $reason = $runner->resumeVerdict()->reason;
        $this->assertStringContainsString($fragment, (string) $reason);
        $state = UpgradeState::query()->orderBy('step_key')->get()->toArray();

        foreach ([['--json' => true], ['--json' => true, '--dry-run' => true]] as $parameters) {
            $report = $this->jsonReport($parameters, expectFailure: true);

            $this->assertSame('blocked', $report['outcome']);
            $this->assertSame([$reason], $report['errors']);
            $this->assertSame([], $report['steps']);
        }

        $this->assertSame(1, Artisan::call('openpne:upgrade-from-3'));
        $this->assertStringContainsString("ERROR {$reason}\nAborted: ", Artisan::output());
        $this->assertSame($state, UpgradeState::query()->orderBy('step_key')->get()->toArray());
        $this->assertDatabaseCount('friend_requests', 0);
    }

    /** @return iterable<string, array{callable(): void, list<UpgradeStep>, string}> */
    public static function blockedStates(): iterable
    {
        $relation = [new FriendshipUpgrade, new FriendRequestUpgrade, new MemberBlockUpgrade];
        $marker = fn () => UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY);

        yield 'no marker' => [fn () => $marker()->delete(), $relation, 'no naming-epoch marker'];
        yield 'another epoch' => [fn () => $marker()->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH - 1])]), $relation, 'naming epoch 4'];
        yield 'unreadable manifest' => [fn () => $marker()->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH, 'manifest' => ['format' => 2]])]), $relation, 'cannot read'];
        yield 'another set of steps' => [fn () => null, [new FriendRequestUpgrade, new FriendshipUpgrade, new BrokenMemberBlockUpgrade], '`FriendRequestUpgrade` (added)'];
    }

    public function test_the_command_runs_the_runner_on_mysql(): void
    {
        $this->seedGraph();
        $this->app->instance(UpgradeRunner::class, $this->runner($this->relationSteps()));

        $this->artisan('openpne:upgrade-from-3')
            ->expectsOutputToContain('DONE FriendshipUpgrade')
            ->assertSuccessful();

        $this->assertDatabaseCount('friendships', 2);
        $this->assertDatabaseHas('openpne4_upgrade_state', ['step_key' => 'FriendshipUpgrade', 'status' => UpgradeState::STATUS_COMPLETED]);
    }

    public function test_each_step_prints_a_start_line_and_a_timed_done_line(): void
    {
        $this->seedGraph();

        $lines = [];
        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $run = array_search('RUN FriendshipUpgrade', $lines, true);
        $this->assertNotFalse($run);
        $this->assertMatchesRegularExpression('/^DONE FriendshipUpgrade: 2 rows \(\d+\.\ds\)$/', $lines[$run + 1]);
        $this->assertMatchesRegularExpression('/^Finished in \d+\.\ds$/', end($lines));
    }

    public function test_the_json_report_replaces_the_human_lines(): void
    {
        $this->seedGraph();
        $this->app->instance(UpgradeRunner::class, $this->runner($this->relationSteps()));

        $report = $this->jsonReport(['--json' => true]);

        $this->assertStringNotContainsString('DONE FriendshipUpgrade', $this->lastOutput);
        $this->assertSame('ok', $report['outcome']);
        $this->assertFalse($report['resumed']);
        $this->assertSame('FriendshipUpgrade', $report['steps'][0]['key']);
        $this->assertSame('done', $report['steps'][0]['status']);
        $this->assertSame(2, $report['steps'][0]['rows']);
        $this->assertIsInt($report['steps'][0]['elapsed_ms']);
        $this->assertSame(DB::connection()->getDatabaseName(), $report['site']);
        $this->assertNull($report['release']);

        $this->assertFalse($this->jsonReport(['--json' => true])['resumed'], 'a completed site runs nothing');
        UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->delete();
        $this->assertTrue($this->jsonReport(['--json' => true])['resumed'], 'without the marker the completed steps are skipped');
    }

    public function test_a_failed_step_is_one_fail_line_without_the_sql(): void
    {
        $this->seedGraph();
        Exceptions::fake();
        $this->app->instance(UpgradeRunner::class, $this->runner([new FriendshipUpgrade, $this->brokenStep()]));

        $report = $this->jsonReport(['--json' => true], expectFailure: true);

        Exceptions::assertReported(QueryException::class);

        $this->assertSame('failed_at_step', $report['outcome']);
        $this->assertSame('BrokenMemberBlockUpgrade', $report['failed_step']);
        $failed = $report['steps'][1];
        $this->assertSame('failed', $failed['status']);
        $this->assertStringStartsWith('SQLSTATE[42S02]', $failed['error']);
        $this->assertStringNotContainsString('INSERT INTO', $failed['error']);
        $this->assertIsInt($failed['elapsed_ms']);
        $this->assertStringNotContainsString('INSERT INTO', (string) UpgradeState::query()->where('step_key', 'BrokenMemberBlockUpgrade')->value('error'));

        $lines = [];
        $this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $fails = array_values(array_filter($lines, fn (string $l): bool => str_starts_with($l, 'FAIL')));
        $this->assertCount(1, $fails);
        $this->assertStringNotContainsString("\n", $fails[0]);
    }

    public function test_a_run_that_fails_in_the_walk_stamps_no_setting(): void
    {
        $this->seedGraph();
        Exceptions::fake();

        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions));

        foreach (['surface_mode', 'brand_favicon_fallback', 'modern_home', 'modern_group_list'] as $key) {
            $this->assertDatabaseMissing('sns_settings', ['key' => $key]);
        }
    }

    public function test_verbose_rethrows_the_failure_after_its_line_and_checkpoint(): void
    {
        $this->seedGraph();
        $lines = [];

        try {
            $this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions(verbose: true), function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $this->fail('the step failure should have been rethrown');
        } catch (QueryException) {
            $this->assertStringContainsString('FAIL BrokenMemberBlockUpgrade:', implode("\n", $lines));
            $this->assertDatabaseHas('openpne4_upgrade_state', ['step_key' => 'BrokenMemberBlockUpgrade', 'status' => UpgradeState::STATUS_FAILED]);
        }
    }

    public function test_a_missing_state_table_is_a_precheck_error_in_the_json_too(): void
    {
        $this->seedGraph();
        // The lane's trait hands the worker on unmigrated after this drop.
        Schema::drop('openpne4_upgrade_state');

        $report = $this->jsonReport(['--json' => true], expectFailure: true);

        $this->assertSame('precheck_error', $report['outcome']);
        $this->assertStringContainsString('openpne4_upgrade_state', $report['errors'][0]);
        $this->assertSame([], $report['steps']);
    }

    public function test_verbose_json_prints_the_report_before_the_rethrow(): void
    {
        $this->seedGraph();
        $this->app->instance(UpgradeRunner::class, $this->runner([new FriendshipUpgrade, $this->brokenStep()]));

        try {
            Artisan::call('openpne:upgrade-from-3', ['--json' => true, '-v' => true]);
            $this->fail('the step failure should have been rethrown under -v');
        } catch (QueryException) {
            $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('failed_at_step', $report['outcome']);
            $this->assertSame('BrokenMemberBlockUpgrade', $report['failed_step']);
            $this->assertNotNull($report['finished_at'], 'the command finishes the report before rethrowing');
        }
    }

    public function test_a_failure_outside_any_step_is_the_runs_and_still_yields_json(): void
    {
        $this->seedGraph();
        Exceptions::fake();
        // --force-restart DELETEs every target before any step runs, so the broken step's missing
        // table makes reset() throw with no step started.
        $this->app->instance(UpgradeRunner::class, $this->runner([new FriendshipUpgrade, $this->brokenStep()]));

        $report = $this->jsonReport(['--json' => true, '--force-restart' => true], expectFailure: true);

        Exceptions::assertReported(QueryException::class);
        $this->assertNotNull($report['finished_at']);
        $this->assertSame('failed_at_step', $report['outcome']);
        $this->assertSame('run', $report['failed_step']);
        $this->assertSame(['run'], array_column($report['steps'], 'key'));
        $this->assertStringStartsWith('SQLSTATE[42S02]', $report['steps'][0]['error']);
        $this->assertStringNotContainsString('DELETE', $report['steps'][0]['error']);
    }

    public function test_the_first_write_stores_the_manifest_and_each_step_its_definition(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());

        $this->assertTrue($runner->run(new RunOptions));

        $epoch = UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->value('metadata');
        $this->assertSame($runner->manifest()->hash(), $epoch['manifest']['hash']);
        $this->assertNull($epoch['release']);
        $this->assertSame((new FriendshipUpgrade)->definition(), UpgradeState::query()->where('step_key', 'FriendshipUpgrade')->value('metadata')['definition']);
    }

    public function test_a_dry_run_on_a_fresh_site_writes_no_row(): void
    {
        $this->seedGraph();

        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions(dryRun: true)));

        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_a_step_added_before_a_completed_one_is_refused_before_any_write(): void
    {
        $this->seedGraph();
        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions), 'stops at the broken step, no marker');
        $this->assertDatabaseCount('friendships', 2);

        foreach ([new RunOptions(dryRun: true), new RunOptions] as $options) {
            $lines = [];
            $ok = $this->runner([new FriendRequestUpgrade, new FriendshipUpgrade, $this->brokenStep()])->run($options, function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

            $this->assertFalse($ok);
            $this->assertStringContainsString('different set of steps: `FriendRequestUpgrade` (added)', implode("\n", $lines));
            $this->assertStringContainsString('--force-restart', implode("\n", $lines));
            $this->assertDatabaseCount('friend_requests', 0);
        }

        // --force-restart clears the manifest with the state and runs the new set.
        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions(forceRestart: true)));
        $this->assertDatabaseCount('friend_requests', 1);
    }

    public function test_the_refusal_comes_before_the_optional_table_is_created(): void
    {
        $this->seedGraph();
        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions));
        $this->assertFalse(Schema::hasTable('diary'));

        // DiaryUpgrade's source is absent: a run that got past the gate would ensureExists it.
        $this->assertFalse($this->runner([new DiaryUpgrade, new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions));

        $this->assertFalse(Schema::hasTable('diary'), 'the gate ran before ensureExists()');
    }

    public function test_a_stored_manifest_with_another_version_is_refused_naming_the_phase(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());
        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions));

        $epoch = UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->first();
        $manifest = $epoch->metadata['manifest'];
        $manifest['phases'][0]['version'] = 'other';
        $epoch->update(['metadata' => ['epoch' => UpgradeRunner::NAMING_EPOCH, 'manifest' => $manifest]]);

        $lines = [];
        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertStringContainsString('`FriendshipUpgrade` (changed)', implode("\n", $lines));
        $this->assertSame('FriendshipUpgrade', $runner->resumeVerdict()->blockingPhase);
    }

    public function test_legacy_state_resumes_and_completes_unverified(): void
    {
        $this->seedGraph();
        UpgradeState::create(['step_key' => UpgradeRunner::EPOCH_KEY, 'status' => UpgradeState::STATUS_COMPLETED, 'metadata' => ['epoch' => UpgradeRunner::NAMING_EPOCH]]);

        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions));

        $marker = UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->first();
        $this->assertFalse($marker->metadata['verified']);
        $this->assertNull($marker->metadata['manifest_hash']);
        $this->assertNull($marker->metadata['release']);
        $this->assertNotNull($marker->metadata['completed_at']);
    }

    public function test_legacy_state_with_every_phase_done_is_adopted_not_walked(): void
    {
        $this->seedGraph();
        $this->assertTrue($this->runner([new FriendshipUpgrade, new MemberBlockUpgrade])->run(new RunOptions));
        // Make it legacy: no manifest on the epoch row, no completion marker (the surface row stays).
        UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH])]);
        UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->delete();

        // A stopped run never stamped the surface: it is resumed, not adopted.
        DB::table('sns_settings')->where('key', 'surface_mode')->delete();
        $this->assertSame('legacy', $this->runner($this->relationSteps())->resumeVerdict()->verdict);
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => 'classic_default']);

        $lines = [];
        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions(dryRun: true), function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertStringContainsString('Completed: the run finished before this version', implode("\n", $lines));
        $this->assertDatabaseMissing('openpne4_upgrade_state', ['step_key' => UpgradeRunner::RUN_KEY]);

        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions));

        $this->assertDatabaseCount('friend_requests', 0); // the step this build added was not run
        $marker = UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->first();
        $this->assertFalse($marker->metadata['verified']);
    }

    public function test_a_manifest_this_version_cannot_read_is_refused_not_resumed(): void
    {
        $this->seedGraph();
        $this->assertFalse($this->runner([new FriendshipUpgrade, $this->brokenStep()])->run(new RunOptions));

        foreach ([['format' => 2, 'phases' => [['id' => 'x']]], 'garbage', ['phases' => 'x'], null, ['format' => 1, 'phases' => 'x']] as $raw) {
            UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH, 'manifest' => $raw])]);

            $lines = [];
            $ok = $this->runner($this->relationSteps())->run(new RunOptions, function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

            $this->assertFalse($ok);
            $this->assertStringContainsString('run manifest this version cannot read', implode("\n", $lines));
            $this->assertDatabaseCount('friend_requests', 0);
        }
    }

    public function test_the_marker_carries_the_build_that_started_the_run(): void
    {
        $this->seedGraph();
        $dir = sys_get_temp_dir().'/release-'.uniqid();
        mkdir($dir);
        $base = $this->app->basePath();
        $this->app->setBasePath($dir);

        try {
            // The same set of steps both times: the first run stops at a refused insert, the second finishes.
            file_put_contents($dir.'/RELEASE', "sha=aaaaaaa\n");
            DB::unprepared("CREATE TRIGGER refuse_blocks BEFORE INSERT ON `member_blocks` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'not yet'");
            $this->assertFalse($this->runner([new FriendshipUpgrade, new MemberBlockUpgrade])->run(new RunOptions), 'started under build A, stopped');
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_blocks');

            file_put_contents($dir.'/RELEASE', "sha=bbbbbbb\n");
            $this->assertTrue($this->runner([new FriendshipUpgrade, new MemberBlockUpgrade])->run(new RunOptions), 'finished under build B');
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_blocks');
            $this->app->setBasePath($base);
            @unlink($dir.'/RELEASE');
            @rmdir($dir);
        }

        $this->assertSame('aaaaaaa', UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->value('metadata')['release']);
        $this->assertSame('aaaaaaa', UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->value('metadata')['release']);
    }

    public function test_a_completed_site_runs_nothing_whatever_changed_since(): void
    {
        $this->seedGraph();
        $this->assertTrue($this->runner([new FriendshipUpgrade, new MemberBlockUpgrade])->run(new RunOptions));
        $marker = UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->first();
        $this->assertTrue($marker->metadata['verified']);

        foreach ([new RunOptions(dryRun: true), new RunOptions] as $options) {
            $lines = [];
            $ok = $this->runner($this->relationSteps())->run($options, function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

            $this->assertTrue($ok);
            $this->assertStringContainsString('Completed: the upgrade of this site finished at', implode("\n", $lines));
            $this->assertStringNotContainsString('--force-restart', implode("\n", $lines));
            $this->assertStringNotContainsString('RUN FriendRequestUpgrade', implode("\n", $lines));
        }
        $this->assertDatabaseCount('friend_requests', 0);
        $this->assertDatabaseMissing('openpne4_upgrade_state', ['step_key' => 'FriendRequestUpgrade']);

        // Another epoch after completion is still "completed", never the restart message.
        UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH - 1])]);
        $lines = [];
        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertStringContainsString('Completed:', implode("\n", $lines));

        // And with the OpenPNE 3 tables gone, as on a live site after the cutover.
        $this->dropSourceTables();
        $lines = [];
        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertStringContainsString('Completed:', implode("\n", $lines));
        $this->assertStringNotContainsString('Aborted', implode("\n", $lines));
        $this->createSourceTables();
    }

    public function test_the_first_completion_wins(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());
        $this->assertTrue($runner->run(new RunOptions));
        $first = UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->value('metadata')['completed_at'];

        $this->travel(2)->minutes();
        $this->assertTrue($runner->run(new RunOptions));

        $this->assertSame($first, UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->value('metadata')['completed_at']);
        $this->assertDatabaseCount('openpne4_upgrade_state', 5);
    }

    public function test_a_failed_marker_write_is_the_runs_failure_and_the_next_run_stamps_it(): void
    {
        $this->seedGraph();
        $runner = $this->runner($this->relationSteps());
        // A unique-key twin on the marker's key with another status: firstOrCreate finds it, so the
        // marker is "written" without being the marker; the simplest injected failure is a trigger.
        DB::unprepared("CREATE TRIGGER refuse_marker BEFORE INSERT ON `openpne4_upgrade_state` FOR EACH ROW BEGIN IF NEW.step_key = 'upgrade_completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'marker refused'; END IF; END");

        try {
            $lines = [];
            $ok = $runner->run(new RunOptions, function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_marker');
        }

        $this->assertFalse($ok);
        $this->assertStringContainsString('FAIL run: SQLSTATE[45000]', implode("\n", $lines));
        $this->assertMatchesRegularExpression('/DONE MemberBlockUpgrade/', implode("\n", $lines), 'the walk itself completed');
        $this->assertDatabaseMissing('openpne4_upgrade_state', ['step_key' => UpgradeRunner::RUN_KEY]);

        $this->assertTrue($runner->run(new RunOptions));
        $this->assertDatabaseHas('openpne4_upgrade_state', ['step_key' => UpgradeRunner::RUN_KEY]);
    }

    private function brokenStep(): UpgradeStep
    {
        return new BrokenMemberBlockUpgrade;
    }

    private string $lastOutput = '';

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function jsonReport(array $parameters, bool $expectFailure = false): array
    {
        $exit = Artisan::call('openpne:upgrade-from-3', $parameters);
        $this->lastOutput = Artisan::output();
        $this->assertSame($expectFailure ? 1 : 0, $exit, $this->lastOutput);

        return json_decode($this->lastOutput, true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_run_forgets_every_cached_map_the_steps_wrote(): void
    {
        $this->seedGraph();
        $this->expectCachesForgotten();

        $this->assertTrue($this->runner($this->relationSteps())->run(new RunOptions));
    }

    public function test_a_failed_run_forgets_the_cached_maps_too(): void
    {
        // The second step writes to a table that does not exist, so the walk stops after the first
        // committed its rows, which a cache warmed before the cutover would otherwise keep hiding.
        $this->seedGraph();
        $broken = new class extends MemberBlockUpgrade
        {
            public function targetTable(): string
            {
                return 'no_such_table';
            }
        };
        $this->expectCachesForgotten();

        $this->assertFalse($this->runner([new FriendshipUpgrade, $broken])->run(new RunOptions));
        $this->assertDatabaseCount('friendships', 2);
    }

    /** After the walk, not before it: the clear is checked against the rows the first step lands. */
    private function expectCachesForgotten(): void
    {
        foreach ([TermService::class, SnsSettingService::class, NavigationService::class, GadgetService::class, MailTemplateService::class] as $service) {
            $this->partialMock($service, function ($mock): void {
                $mock->shouldReceive('clearCache')->atLeast()->once()->andReturnUsing(function (): void {
                    $this->assertSame(2, DB::table('friendships')->count(), 'a cache was cleared before the walk landed its rows');
                });
            });
        }
    }

    /** @param list<UpgradeStep> $steps */
    private function runner(array $steps): UpgradeRunner
    {
        return new UpgradeRunner(new InsertSelectCompiler, $steps);
    }

    /** @return list<UpgradeStep> */
    private function relationSteps(): array
    {
        return [new FriendshipUpgrade, new FriendRequestUpgrade, new MemberBlockUpgrade];
    }

    private function seedGraph(): void
    {
        [$a, $b, $c, $d, $e, $f] = $this->activeMembers(6);
        $this->seedRelationship($a, $b, ['is_friend' => 1]);
        $this->seedRelationship($b, $a, ['is_friend' => 1]);
        $this->seedRelationship($c, $d, ['is_friend_pre' => 1]);
        $this->seedRelationship($e, $f, ['is_access_block' => 1]);
    }

    private function seedRelationship(Member $from, Member $to, array $flags): void
    {
        DB::table('member_relationship')->insert(array_merge([
            'member_id_from' => $from->id,
            'member_id_to' => $to->id,
            'is_friend' => null,
            'is_friend_pre' => null,
            'is_access_block' => null,
            'created_at' => '2018-01-02 03:04:05',
            'updated_at' => '2018-01-02 03:04:05',
        ], $flags));
    }
}

/** Writes to a table that does not exist, so its INSERT fails after the earlier step committed; a named class so its checkpoint key is stable. */
final class BrokenMemberBlockUpgrade extends MemberBlockUpgrade
{
    public function targetTable(): string
    {
        return 'no_such_table';
    }
}
