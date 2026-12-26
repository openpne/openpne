<?php

namespace App\Upgrade\Runner;

use App\Console\Commands\SetupCommand;
use App\Mail\Template\MailTemplateService;
use App\Models\UpgradeState;
use App\Services\GadgetService;
use App\Services\NavigationService;
use App\Services\SnsSettingService;
use App\Services\TermService;
use App\Support\FaviconFallback;
use App\Support\ModernGroupList;
use App\Support\ModernHome;
use App\Support\ReleaseMarker;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceSchema;
use App\Upgrade\StepRegistry;
use App\Upgrade\Steps\DirectMessageMailSettingUpgrade;
use App\Upgrade\Steps\FileUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\GadgetConfigUpgrade;
use App\Upgrade\Steps\GadgetUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use App\Upgrade\Steps\MemberProfileUpgrade;
use App\Upgrade\Steps\NavigationUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use App\Upgrade\Steps\TermOverrideUpgrade;
use App\Upgrade\Steps\TimelinePostUpgrade;
use App\Upgrade\Steps\UploadFileFeatureUpgrade;
use App\Upgrade\Steps\WithdrawnMemberTermUpgrade;
use App\Upgrade\UpgradeStep;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Walks the steps in registry order, each in its own transaction with its checkpoint, and runs the
 * post-walk passes; console-free (an output closure) and registry-injectable (tests pass a step
 * subset).
 */
final class UpgradeRunner
{
    /**
     * Bumped whenever the upgrade's own identifiers (step class names, target tables) are renamed; a
     * resume under another epoch aborts. 2 = Message → DirectMessage, 3 = Community → Group,
     * 4 = CommunityTopic → GroupTopic, 5 = CommunityEvent → GroupEvent.
     */
    public const NAMING_EPOCH = 5;

    /** The `step_key` the epoch marker occupies. Not a step: no registry entry ever bears this name. */
    public const EPOCH_KEY = 'naming_epoch';

    /** The tables a new-site install (`openpne:install`, a registration) writes, which the walk fills from OpenPNE 3 instead. */
    public const INSTALL_TABLES = ['navigations', 'navigation_translations', 'gadgets', 'profiles', 'profile_translations', 'banners', 'members'];

    /** Every row of these names a member, or a post, by an id no foreign key carries; reset() empties them. */
    public const MEMBER_OWNED_TABLES = ['admin_operations', 'oauth_refresh_tokens', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_device_codes', 'personal_access_tokens', 'notifications', 'push_subscriptions', 'password_reset_tokens', 'polls'];

    public const PENDING_ADMIN_INVITE_MESSAGE = 'the new site\'s table `admin_role_invites` holds an administrator invite (openpne:admin:invite), whose registration, while it is live, would make an administrator of the upgraded site. Restore the schema fresh, or rerun with --force-restart, which empties it first.';

    /** The `step_key` of the completion marker, written once on the first full success; not a step either. */
    public const RUN_KEY = 'upgrade_completed';

    /** The `step_key` a reset holds while it empties the targets; one left behind is a restart that stopped partway. */
    public const RESET_KEY = 'reset_running';

    /** Ends every refusal to resume. A site completed before the completion marker existed can be refused too, so it names who may restart. */
    private const RESTART_ADVICE = 'finish it with the build that started it, or, on a site nobody uses yet, start over with --force-restart, which empties the new site\'s tables. If that run stops on `file` and `file_bin`, start again from a fresh database (docs/upgrading-from-openpne3.md, stages 1 and 2).';

    public const LEGACY_SPLIT_MESSAGE = 'the upgrade state was written before this version recorded the set of steps, and MemberNotificationSettingUpgrade, completed by an older build, copied the direct-message mail settings that this version copies in DirectMessageNewMailSettingUpgrade and DirectMessageNewOnlyFriendsMailSettingUpgrade, so it cannot be resumed — '.self::RESTART_ADVICE;

    /** @param list<UpgradeStep>|null $steps */
    public function __construct(
        private readonly InsertSelectCompiler $compiler,
        private readonly ?array $steps = null,
    ) {}

    /**
     * Preflights the source, then walks every step; returns false on an aborting source error or a
     * step failure (resumable). A missing required table/column aborts before any write (dry-run too);
     * an absent optional plugin group is created empty so its steps no-op, and dropped afterwards.
     */
    public function run(RunOptions $options, ?Closure $out = null, ?RunReport $report = null): bool
    {
        $report ??= new RunReport($out, $options->verbose, $options->dryRun);

        try {
            $ok = $this->execute($options, $report);

            // After execute()'s finally dropped the created tables, inside this try so a failing
            // write is the run's failure and the next run stamps it; never on a dry run.
            if ($ok && ! $options->dryRun) {
                $this->stampCompletion();
            }
        } catch (Throwable $e) {
            // A failure a step already recorded (and, under verbose, rethrew) passes through; one nothing owns is the run's.
            if (! $report->isFailed()) {
                report($e);
                $report->failed('run', RunReport::failureMessage($e), $e);
            } elseif ($options->verbose) {
                throw $e;
            } else {
                report($e);
            }
            $ok = false;
        }

        $report->finish($ok);

        return $ok;
    }

    private function execute(RunOptions $options, RunReport $report): bool
    {
        // Read before the preflight (state table only, so a completed site whose OpenPNE 3 tables are gone still answers), never for --force-restart, the escape hatch every refusal names, its dry run included.
        $verdict = $options->forceRestart ? new ResumeVerdict(ResumeVerdict::FRESH) : $this->resumeVerdict();
        if ($verdict->verdict === ResumeVerdict::COMPLETED) {
            $report->line('Completed: '.$verdict->reason.'; nothing to do (openpne:upgrade-status reports what has changed since).');

            return true;
        }
        if ($verdict->verdict === ResumeVerdict::LEGACY_COMPLETE) {
            // Adopted rather than walked: a walk would run a step this build added against a site in service.
            if (! $options->dryRun) {
                $this->stampCompletion();
            }
            $report->line('Completed: the run finished before this version recorded the set of steps; nothing to do (the completion is recorded as unverified, and openpne:verify-upgrade tells whether every step is there).');

            return true;
        }
        if ($verdict->verdict === ResumeVerdict::BLOCKED) {
            self::refuse($report, $verdict);

            return false;
        }

        // Not under --force-restart: reset() empties these tables, so a restart is the recovery the refusal names.
        if ($verdict->verdict === ResumeVerdict::FRESH && ! $options->forceRestart) {
            $installed = $this->installedTargetTables();
            foreach ($installed as $table) {
                $report->error(self::installedTargetMessage($table));
            }
            // No step writes the invites, so the table check above cannot see one awaiting its registration.
            if (DB::table('admin_role_invites')->exists()) {
                $installed[] = 'admin_role_invites';
                $report->error(self::PENDING_ADMIN_INVITE_MESSAGE);
            }
            if ($installed !== []) {
                $report->abort('the new site\'s schema is not empty; nothing was migrated.');

                return false;
            }
        }

        $report->line('Checking the OpenPNE 3 data. Nothing is printed until it is done, which takes minutes on a large site.');

        $preflight = new SourcePreflight($this->steps(), SourceSchema::default());
        $source = $preflight->inspect($options->sourcePrefix, $options->sourceDatabase);

        $fileBin = new FileBinMigration;
        $migratesFiles = in_array('files', $this->targetTables(), true);

        // Only on a clean structural verdict: every row check reads the tables and columns it guards.
        $rows = $source->hasErrors() ? new PreflightReport([], []) : $this->inspectRows($options, $preflight, $source);

        foreach ([...$source->tableErrors, ...$source->columnErrors, ...$rows->errors] as $error) {
            $report->error($error);
        }

        // Before the abort, not after: these are already known, and an operator preparing a cutover
        // should see everything the source needs fixed in one run rather than one abort at a time.
        foreach ($rows->warnings as $warning) {
            $report->warning($warning);
        }

        if ($source->hasErrors() || $rows->hasErrors()) {
            $report->abort('the OpenPNE 3 source did not pass preflight; nothing was migrated.');

            return false;
        }

        // After the structural verdict (the scan reads guarded columns) and before the plan/run split,
        // so a dry run shows the unrecognised names and the absent plugins too.
        foreach ($source->absentOptional as $table) {
            $report->warning(new Warning(SourcePreflight::W_ABSENT_PLUGIN, SourcePreflight::absentPluginMessage($table)));
        }
        foreach ($preflight->unknownSourceNameWarnings($options->sourcePrefix, $options->sourceDatabase) as $warning) {
            $report->warning($warning);
        }

        if ($this->readsSourceTable('sns_config')) {
            $notice = new UncopiedSettingsNotice;
            foreach ($notice->inspect($options->sourcePrefix, $options->sourceDatabase) as $line) {
                $report->warning($line);
            }
            foreach ($notice->envHints($options->sourcePrefix, $options->sourceDatabase) as $key => $value) {
                $report->envHint($key, $value);
            }
        }

        if ($options->dryRun) {
            foreach ($source->absentOptional as $table) {
                $report->line("PLAN would create empty source table `{$table}` (".SourcePreflight::absentPluginMessage($table).')');
            }
            if ($migratesFiles) {
                $fileBin->plan($options->sourcePrefix, $options->sourceDatabase, $report);
            }
            (new PasswordWrap)->plan($report);
            (new ActivityTemplateTransform)->plan($report);
            (new EmojiTransform)->plan($report);
            (new SitePolicyMarkdownTransform)->plan($report);
            (new OperatorMarkdownTransform)->plan($report);
            (new TalkReadCursorBackfill)->plan($report);
            (new BoardBumpBackfill)->plan($report);
            if ((new IdSequenceCarryover)->checkpointKeys($this->targetTables(), $this->sourceTables()) !== []) {
                (new IdSequenceCarryover)->plan($report);
            }
            foreach ($this->steps() as $step) {
                if ($step instanceof UploadFileFeatureUpgrade) {
                    $step->plan($options->sourcePrefix, $options->sourceDatabase, $report);
                }
            }
            if ((new ClassicThemeSelection)->checkpointKeys($this->targetTables(), $this->sourceTables()) !== []) {
                (new ClassicThemeSelection)->plan($report);
            }
            if ((new RegistrationModeSelection)->checkpointKeys($this->targetTables(), $this->sourceTables()) !== []) {
                (new RegistrationModeSelection)->plan($options->sourcePrefix, $options->sourceDatabase, $options->forceRestart, $report);
            }
            $report->line('PLAN would set surface_mode=classic_default if unset (keep the migrated site on the Classic surface).');
            $report->line('PLAN would set brand_favicon_fallback=none if unset (no browser-tab icon, as in OpenPNE 3).');
            $report->line("PLAN would set modern_home=whats_new if unset (the Modern home shows the What's new lists, the page nearest the OpenPNE 3 home).");
            $report->line('PLAN would set modern_group_list=group if unset (a joined group opens its top under Modern, as an OpenPNE 3 community did, rather than its talk).');
            if (in_array('gadget_configs', $this->targetTables(), true)) {
                (new HomeNoticeStamp)->plan($options->sourcePrefix, $options->sourceDatabase, $report);
            }
            if ($this->readsSourceTable('sns_config')) {
                foreach ((new SnsSettingUpgrade)->op3FormDefaults() as $key => $value) {
                    $report->line("PLAN would set {$key}={$value} if unset (the OpenPNE 3 default where the site never saved the setting).");
                }
            }

            return $this->walk($options, $report);
        }

        // Only now that the source is verified do we clear targets for --force-restart — otherwise a
        // bad source would let the restart delete existing data and then abort on the preflight.
        if ($options->forceRestart) {
            $this->reset($report);
        }

        // After the restart (which clears the epoch row with the rest of the state): the restart
        // is exactly the escape hatch the refusal names, and a fresh state is stamped here.
        $this->stampRun();

        $created = $preflight->ensureExists($source->absentOptional, $options->sourcePrefix, $options->sourceDatabase);

        try {
            if ($migratesFiles && ! $fileBin->snapshot($options->sourcePrefix, $options->sourceDatabase, $report)) {
                return false;
            }

            $walked = $this->walk($options, $report);

            // Not rescued: a map read during preflight is memoized, and a pass rendering with it
            // would commit the stock wording, so a clear that fails must fail the run.
            $this->forgetCachedMaps();

            // Wrap after the walk: the steps land the OpenPNE 3 MD5 verbatim (bcrypt is not
            // expressible in an INSERT...SELECT), and this pass converts it before the run can
            // complete — verify-upgrade holds the cutover to zero bare-MD5 rows.
            if ($walked) {
                $walked = (new PasswordWrap($options->processes))->run($this->targetTables(), $report);
            }

            // Render the template activities after the walk: PHP over serialized parameters, and the
            // source is read again for them.
            if ($walked) {
                $walked = (new ActivityTemplateTransform)->run($this->targetTables(), $options->sourcePrefix, $options->sourceDatabase, $report);
            }

            // Rewrite carrier-emoji codes to Unicode after the walk: the mapping is per-row PHP, not
            // expressible in an INSERT...SELECT, and only now is every text table populated.
            if ($walked) {
                $walked = (new EmojiTransform)->run($this->targetTables(), $report);
            }

            // Reformat the policy bodies after the walk: OpenPNE 3 stored them as raw HTML honouring
            // newlines, OpenPNE renders them as Markdown, and no INSERT...SELECT can bridge that.
            if ($walked) {
                $walked = (new SitePolicyMarkdownTransform)->run($this->targetTables(), $report);
            }

            if ($walked) {
                $walked = (new OperatorMarkdownTransform)->run($this->targetTables(), $report);
            }

            // Only after the messages landed: the membership step leaves the read cursor at the
            // schema default, a wall-clock stamp the migrated history must not be measured against.
            if ($walked) {
                $walked = (new TalkReadCursorBackfill)->run($this->targetTables(), $report);
            }

            // Only after the comments landed: the thread steps write created_at as the placeholder.
            if ($walked) {
                $walked = (new BoardBumpBackfill)->run($this->targetTables(), $report);
            }

            // Only after the walk: InnoDB raises the counter past every id the steps insert.
            if ($walked) {
                $walked = (new IdSequenceCarryover)->run($this->targetTables(), $this->sourceTables(), $options->sourcePrefix, $options->sourceDatabase, $report);
            }

            // After the settings step: the skin is decided by two source tables at once, which no
            // INSERT...SELECT over one of them can express; gated on sns_config as the preflight is.
            if ($walked && (new ClassicThemeSelection)->checkpointKeys($this->targetTables(), $this->sourceTables()) !== []) {
                $walked = (new ClassicThemeSelection)->run($this->targetTables(), $options->sourcePrefix, $options->sourceDatabase, $report);
            }

            if ($walked && (new RegistrationModeSelection)->checkpointKeys($this->targetTables(), $this->sourceTables()) !== []) {
                $walked = (new RegistrationModeSelection)->run($this->targetTables(), $options->sourcePrefix, $options->sourceDatabase, $report);
            }

            // Only after the walk: the FK target `files` must hold every row the bytes pair with, since
            // the rewire validates nothing, and no step touches file_bin.
            if ($walked && $migratesFiles) {
                $walked = $fileBin->move($options->sourcePrefix, $options->sourceDatabase, $report)
                    && $fileBin->rewire($report);
            }

            // Only after a full success (walk + BLOBs) so a post-walk failure never leaves the mode
            // stamped without the data behind it.
            if ($walked && $this->stampSurfaceMode($report) && $migratesFiles) {
                $report->nextStep('Each migrated picture is made on its first view; `php artisan openpne:image-cache warm --limit N` makes the newest ones ahead of time, run as often as wanted.');
            }

            // Not in the chain above: a site whose operator set the surface before the first
            // completion still gets these stamps.
            if ($walked) {
                $this->stampFaviconFallback($report);
                $this->stampModernHome($report);
                $this->stampModernGroupList($report);
                (new HomeNoticeStamp)->run($this->targetTables(), $options->sourcePrefix, $options->sourceDatabase, $report);
            }
            if ($walked && $this->readsSourceTable('sns_config')) {
                $this->stampOp3FormDefaults();
            }

            return $walked;
        } finally {
            $preflight->drop($created, $options->sourcePrefix, $options->sourceDatabase);
            // Reported, not thrown: a cache store that is down must not replace the run's own outcome.
            rescue(fn () => $this->forgetCachedMaps());
        }
    }

    /**
     * The checks that read source rows, each run only when this run has the steps it speaks for, in
     * the order their findings are reported. An error is a row no step can migrate correctly.
     */
    private function inspectRows(RunOptions $options, SourcePreflight $preflight, SourcePreflightReport $source): PreflightReport
    {
        $from = [$options->sourcePrefix, $options->sourceDatabase];
        $readTables = array_values(array_diff($this->readSourceTables(), $source->absentOptional));
        (new SourceStatistics)->refresh(...$from, tables: $readTables);
        $migratesFiles = in_array('files', $this->targetTables(), true);
        $reports = [];

        if ($migratesFiles) {
            $reports[] = new PreflightReport((new FileBinMigration)->preflight(...$from), []);
        }
        if (in_array('mail_template_translations', $this->targetTables(), true)) {
            $reports[] = (new MailTemplatePreflight)->inspect(...$from);
        }
        $references = $preflight->inactiveMemberReferences(...$from, absentOptional: $source->absentOptional);
        $reports[] = new PreflightReport(self::memberReferenceErrors($references), array_map(
            static fn (string $reference, int $rows): Warning => new Warning(SourcePreflight::W_AUTHOR_MISSING, SourcePreflight::authorMissingMessage($reference, $rows), $rows),
            array_keys($references['authorless']),
            $references['authorless'],
        ));
        $reports[] = (new OrphanRowPreflight)->inspect($this->steps(), ...$from, readTables: $readTables);
        if ($this->readsSourceTable('activity_data')) {
            $reports[] = (new ActivityPreflight)->inspect(...$from);
        }
        $reports[] = (new NicePreflight)->inspect(...$from, readTables: $readTables);
        if ($migratesFiles) {
            $sharedFileError = (new FileOwnerPreflight)->inspect(...$from, readTables: $readTables);
            $reports[] = new PreflightReport($sharedFileError === null ? [] : [$sharedFileError], []);
        }
        if ($this->hasStep(TermOverrideUpgrade::class)) {
            $reports[] = new PreflightReport((new TermOverridePreflight)->inspect(...$from), []);
        }
        if ($this->hasStep(WithdrawnMemberTermUpgrade::class)) {
            $reports[] = new PreflightReport((new WithdrawnMemberTermPreflight)->inspect(...$from), []);
        }
        if ($this->hasStep(FileUpgrade::class)) {
            $reports[] = (new UploadFileOwnerPreflight)->inspect(...$from, readTables: $readTables);
        }
        if ($this->hasStep(GroupUpgrade::class)) {
            $reports[] = (new AdminRequestPreflight)->inspect(...$from);
        }
        if ($this->hasStep(FriendshipUpgrade::class)) {
            $reports[] = (new FriendPairPreflight)->inspect(...$from);
        }
        if ($this->hasStep(PluginFeatureUpgrade::class) && $this->hasStep(GadgetUpgrade::class) && $this->hasStep(TimelinePostUpgrade::class)) {
            $reports[] = (new TimelinePluginPreflight)->inspect(...$from);
        }
        if ($this->hasStep(GadgetConfigUpgrade::class)) {
            $reports[] = (new SmartphoneAreaPreflight)->inspect(...$from);
        }
        $reports[] = (new LeftPluginPreflight)->inspect(...$from);
        if ($this->hasStep(MemberProfileUpgrade::class)) {
            $reports[] = (new ProfileAnswerPreflight)->inspect(...$from);
        }
        if ($this->hasStep(NavigationUpgrade::class)) {
            $reports[] = (new NavigationPreflight)->inspect(...$from);
        }
        $reports[] = (new LoginPreflight)->inspect($this->steps(), ...$from);
        $reports[] = new PreflightReport((new ZeroDatePreflight($this->steps(), SourceSchema::default(), $this->compiler))->inspect(...$from, absentOptional: $source->absentOptional), []);

        return PreflightReport::merge($reports);
    }

    /**
     * Every step and every pass commits its own rows, so each map they wrote and the app caches for an
     * hour is stale after the walk and when the run ends, however it ends; an app warmed before the
     * cutover would otherwise serve the stock rows until the TTL.
     */
    private function forgetCachedMaps(): void
    {
        app(TermService::class)->clearCache();
        app(SnsSettingService::class)->clearCache();
        app(NavigationService::class)->clearCache();
        app(GadgetService::class)->clearCache();
        app(MailTemplateService::class)->clearCache();
    }

    /**
     * Insert-if-absent, so a re-run never clobbers a later operator switch (surface_mode has no
     * OpenPNE 3 source column). True only for the run that inserted it, which is the run that first
     * completed the site and so carries the next steps.
     */
    private function stampSurfaceMode(RunReport $report): bool
    {
        $inserted = DB::table('sns_settings')->insertOrIgnore([
            'key' => SnsSettingKey::SurfaceMode->value,
            'value' => SnsSettingKey::SurfaceMode->encode(SurfaceMode::ClassicDefault),
        ]);

        app(SnsSettingService::class)->clearCache();

        if ($inserted > 0) {
            $report->nextStep('Surface set to classic_default; switch to modern_only under Settings > Basic SNS settings in the admin panel, or with `php artisan openpne:surface-mode modern_only`, once the Modern migration is complete.');
        }

        return $inserted > 0;
    }

    /** Insert-if-absent like the surface stamp: OpenPNE 3 showed no browser-tab icon, and the operator's later choice stands. */
    private function stampFaviconFallback(RunReport $report): void
    {
        $inserted = DB::table('sns_settings')->insertOrIgnore([
            'key' => SnsSettingKey::BrandFaviconFallback->value,
            'value' => SnsSettingKey::BrandFaviconFallback->encode(FaviconFallback::None),
        ]);

        app(SnsSettingService::class)->clearCache();

        if ($inserted > 0) {
            $report->nextStep('No browser-tab icon, as in OpenPNE 3; choose the generated icon or upload one on the Site look settings page.');
        }
    }

    /**
     * Insert-if-absent like the surface stamp: the digest is the Modern page nearest the OpenPNE 3
     * home, and the operator's later choice stands.
     */
    private function stampModernHome(RunReport $report): void
    {
        $inserted = DB::table('sns_settings')->insertOrIgnore([
            'key' => SnsSettingKey::ModernHome->value,
            'value' => SnsSettingKey::ModernHome->encode(ModernHome::WhatsNew),
        ]);

        app(SnsSettingService::class)->clearCache();

        if ($inserted > 0) {
            $report->nextStep('The Modern home shows the What\'s new lists, the page nearest the OpenPNE 3 home; "Page shown as home" on the Site look settings page offers the other.');
        }
    }

    /**
     * Insert-if-absent like the surface stamp: an OpenPNE 3 community opened on its top, and the
     * operator's later choice stands.
     */
    private function stampModernGroupList(RunReport $report): void
    {
        $inserted = DB::table('sns_settings')->insertOrIgnore([
            'key' => SnsSettingKey::ModernGroupList->value,
            'value' => SnsSettingKey::ModernGroupList->encode(ModernGroupList::Group),
        ]);

        app(SnsSettingService::class)->clearCache();

        if ($inserted > 0) {
            $report->nextStep('Under Modern a joined group opens its top, as an OpenPNE 3 community did, rather than its talk; "Page a joined group opens" in the group settings offers the talk.');
        }
    }

    /** Insert-if-absent after the settings step, so a copied or operator-set row stands. */
    private function stampOp3FormDefaults(): void
    {
        foreach ((new SnsSettingUpgrade)->op3FormDefaults() as $key => $value) {
            DB::table('sns_settings')->insertOrIgnore(['key' => $key, 'value' => $value]);
        }

        app(SnsSettingService::class)->clearCache();
    }

    /**
     * The verdict and the stamp as one call, for a test without a MySQL source: refuses (abort) what
     * resumeVerdict() blocks, else stamps the epoch row unless $dryRun (a completed site needs no stamp).
     */
    public function claimNamingEpoch(?RunReport $report = null, bool $dryRun = false): bool
    {
        $report ??= new RunReport;
        $verdict = $this->resumeVerdict();

        if ($verdict->verdict === ResumeVerdict::BLOCKED) {
            self::refuse($report, $verdict);

            return false;
        }

        if (! $dryRun && $verdict->verdict !== ResumeVerdict::COMPLETED) {
            $this->stampRun();
        }

        return true;
    }

    private static function refuse(RunReport $report, ResumeVerdict $verdict): void
    {
        $report->error((string) $verdict->reason);
        $report->abort('this version cannot resume the upgrade state; nothing was migrated.', RunReport::OUTCOME_BLOCKED);
    }

    /**
     * Reads the state table only (no source), so it is safe before the preflight and for the status
     * command. The completion marker is checked first: a rename or a changed step after completion
     * must never answer with --force-restart, which on a live site is the site's data.
     */
    public function resumeVerdict(): ResumeVerdict
    {
        // Before the completion: nothing the other rows say holds once their tables are being emptied.
        if (UpgradeState::query()->where('step_key', self::RESET_KEY)->exists()) {
            return new ResumeVerdict(ResumeVerdict::BLOCKED, 'a --force-restart stopped while it was emptying the new site\'s tables; run it again with --force-restart');
        }

        $completed = UpgradeState::query()->where('step_key', self::RUN_KEY)->first();
        if ($completed !== null) {
            $at = $completed->metadata['completed_at'] ?? $completed->finished_at?->toIso8601String() ?? 'an earlier run';

            return new ResumeVerdict(ResumeVerdict::COMPLETED, "the upgrade of this site finished at {$at}");
        }

        $marker = UpgradeState::query()->where('step_key', self::EPOCH_KEY)->first();

        if ($marker === null) {
            // Checkpoints without a marker predate the marker itself (or were written by a version
            // that named steps differently), which is exactly the state this guard exists to refuse —
            // adopting it would leave the renamed steps looking never-run.
            if (UpgradeState::query()->exists()) {
                return new ResumeVerdict(ResumeVerdict::BLOCKED, 'the upgrade state has checkpoints but no naming-epoch marker, so it was '
                    .'written under earlier step/table names and cannot be resumed — '.self::RESTART_ADVICE);
            }

            return new ResumeVerdict(ResumeVerdict::FRESH);
        }

        // An absent/garbled epoch is a marker this version cannot vouch for: treat it as a mismatch
        // rather than adopt the run.
        $found = $marker->metadata['epoch'] ?? null;
        if ($found !== self::NAMING_EPOCH) {
            return new ResumeVerdict(ResumeVerdict::BLOCKED, sprintf(
                'the upgrade state was written under naming epoch %s, but this version is epoch %d. '
                .'Its checkpoints name steps and tables that have since been renamed, so it cannot be resumed — %s',
                var_export($found, true),
                self::NAMING_EPOCH,
                self::RESTART_ADVICE,
            ));
        }

        $metadata = (array) $marker->metadata;
        if (! array_key_exists('manifest', $metadata)) {
            if (self::legacyLooksComplete()) {
                return new ResumeVerdict(ResumeVerdict::LEGACY_COMPLETE);
            }

            // An older build's checkpoint also copied the direct-message mail rows, which the steps after it would insert again.
            $split = class_basename(MemberNotificationSettingUpgrade::class);
            if ($this->hasStep(DirectMessageMailSettingUpgrade::class) && $this->isCompleted($split)
                && $this->checkpointDefinition($split) !== (new MemberNotificationSettingUpgrade)->definition()) {
                return new ResumeVerdict(ResumeVerdict::BLOCKED, self::LEGACY_SPLIT_MESSAGE, $split);
            }

            return new ResumeVerdict(ResumeVerdict::LEGACY);
        }

        // Present but unreadable (another format, a garbled row, a null) is refused like a garbled epoch, not read as legacy.
        $raw = $metadata['manifest'];
        $format = is_array($raw) ? ($raw['format'] ?? null) : null;
        $stored = $format === RunManifest::FORMAT ? RunManifest::fromStored($raw) : null;
        if ($stored === null) {
            $why = $format === RunManifest::FORMAT ? 'its phases are not readable' : 'format '.var_export($format, true).' where this version reads '.RunManifest::FORMAT;

            return new ResumeVerdict(ResumeVerdict::BLOCKED, "the upgrade state carries a run manifest this version cannot read ({$why}), so it cannot be resumed — ".self::RESTART_ADVICE);
        }

        $difference = $this->manifest()->firstDifference($stored);
        if ($difference !== null) {
            return new ResumeVerdict(
                ResumeVerdict::BLOCKED,
                "the upgrade state was written under a different set of steps: {$difference}, so it cannot be resumed — ".self::RESTART_ADVICE.self::zoneAdvice($metadata),
                trim(explode(' ', $difference)[0], '`'),
            );
        }

        return new ResumeVerdict(ResumeVerdict::OK);
    }

    /**
     * Legacy state carries no manifest, so the set it ran under is unknown: it is taken as complete
     * when nothing is failed or running and the surface_mode row exists, which only a full success
     * (or an operator's switch before one, from the command or the Basic SNS settings page) writes.
     */
    public static function legacyLooksComplete(): bool
    {
        $rows = UpgradeState::query()->where('step_key', '!=', self::EPOCH_KEY);

        return (clone $rows)->exists()
            && ! (clone $rows)->whereIn('status', [UpgradeState::STATUS_RUNNING, UpgradeState::STATUS_FAILED])->exists()
            && DB::table('sns_settings')->where('key', SnsSettingKey::SurfaceMode->value)->exists();
    }

    /** This run's phases in the order they finish; the PHP phases list themselves out when they have no checkpoint to write. */
    public function manifest(): RunManifest
    {
        return RunManifest::build($this->steps(), self::phases(), $this->targetTables(), $this->sourceTables());
    }

    /**
     * Every phase of this run in manifest order with the checkpoint keys it writes: a step's own key,
     * a pass's keys for these targets, and the keys a pass may or may not write (file_bin's move).
     *
     * @return array<string, array{kind: string, version: string, keys: list<string>, optional: list<string>}>
     */
    public function phaseCheckpoints(): array
    {
        $out = [];
        foreach ($this->steps() as $step) {
            if ($step->pendingTargets() === []) {
                $out[class_basename($step)] = ['kind' => 'step', 'version' => $step->definition(), 'keys' => [class_basename($step)], 'optional' => []];
            }
        }
        foreach (self::phases() as $phase) {
            $keys = $phase->checkpointKeys($this->targetTables(), $this->sourceTables());
            if ($keys !== []) {
                $out[class_basename($phase)] = ['kind' => 'pass', 'version' => $phase->version(), 'keys' => $keys, 'optional' => $phase instanceof FileBinMigration ? FileBinMigration::optionalKeys() : []];
            }
        }

        return $out;
    }

    /** @return list<Phase> the post-walk passes in run order, then the file_bin migration */
    public static function phases(): array
    {
        return [new PasswordWrap, new ActivityTemplateTransform, new EmojiTransform, new SitePolicyMarkdownTransform, new OperatorMarkdownTransform, new TalkReadCursorBackfill, new BoardBumpBackfill, new IdSequenceCarryover, new ClassicThemeSelection, new RegistrationModeSelection, new FileBinMigration];
    }

    /**
     * The steps read OpenPNE 3's times in the site's zone, so another zone makes other steps of them.
     *
     * @param  array<string, mixed>  $metadata  what a run left
     */
    public static function zoneAdvice(array $metadata): string
    {
        $ranIn = $metadata['timezone'] ?? null;
        $now = config('app.timezone');

        return $ranIn === null || $ranIn === $now ? '' : ". It ran with APP_TIMEZONE={$ranIn}, and .env has {$now} now: put {$ranIn} back first";
    }

    /** Creates the epoch row with this run's manifest when the state is fresh; an existing row is this build's (the verdict said so). */
    private function stampRun(): void
    {
        if (UpgradeState::query()->where('step_key', self::EPOCH_KEY)->exists()) {
            return;
        }

        UpgradeState::create([
            'step_key' => self::EPOCH_KEY,
            'status' => UpgradeState::STATUS_COMPLETED,
            'metadata' => ['epoch' => self::NAMING_EPOCH, 'manifest' => $this->manifest(), 'release' => ReleaseMarker::sha(), 'timezone' => config('app.timezone'), 'stamped_at' => now()->toIso8601String()],
            'finished_at' => now(),
        ]);
    }

    /**
     * The first full success wins. Vouches for the manifest only when this state's first write stamped
     * one and it is still the current one; legacy state is marked unverified rather than vouched for
     * with the current build.
     */
    private function stampCompletion(): void
    {
        $marker = UpgradeState::query()->where('step_key', self::EPOCH_KEY)->first();
        $stored = $marker === null ? null : RunManifest::fromStored((array) ($marker->metadata['manifest'] ?? []));
        $verified = $stored !== null && $stored->hash() === $this->manifest()->hash();

        UpgradeState::firstOrCreate(['step_key' => self::RUN_KEY], [
            'status' => UpgradeState::STATUS_COMPLETED,
            'finished_at' => now(),
            'metadata' => [
                'verified' => $verified,
                'manifest_hash' => $verified ? $stored->hash() : null,
                'release' => $verified ? ($marker->metadata['release'] ?? null) : null,
                'timezone' => $verified ? ($marker->metadata['timezone'] ?? null) : null,
                'completed_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /** The per-step loop: skip not-runnable / already-completed, else compile + (plan or run) each. */
    private function walk(RunOptions $options, RunReport $report): bool
    {
        // The default of 1,024 bytes would refuse a long list of choices (MemberProfileUpgrade).
        DB::statement('SET SESSION group_concat_max_len = 1048576');

        foreach ($this->steps() as $step) {
            $key = class_basename($step);

            if ($step->pendingTargets() !== []) {
                $report->skipped($key, 'not runnable (pending: '.implode(', ', array_keys($step->pendingTargets())).')');

                continue;
            }

            // A restart's dry run still sees the checkpoints its reset would clear.
            if (! $options->forceRestart && $this->isCompleted($key)) {
                $report->skipped($key, 'already completed');

                continue;
            }

            $sql = $this->compiler->compile($step, $options->sourcePrefix, '', $options->sourceDatabase, null);

            if ($options->dryRun) {
                $report->planned($key);
                $report->line($sql);

                continue;
            }

            if (! $this->runStep($key, $sql, $step->definition(), $report)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Clears the upgrade-owned target tables (verbatim ids would collide on re-insert) and the
     * checkpoints; DELETE, because an FK-referenced table like `files` refuses TRUNCATE even with
     * checks off (error 1701). The file_bin FK onto `files` is dropped first so the DELETE cannot
     * cascade into the BLOBs, which no step owns; rewire re-adds it.
     */
    public function reset(?RunReport $report = null): void
    {
        $report ??= new RunReport;

        $sessions = (string) config('session.driver');
        // The array driver keeps nothing past its own process.
        if (! in_array($sessions, ['database', 'array'], true)) {
            throw new RuntimeException("A reset signs everyone out by emptying the database session store, and session.driver `{$sessions}` keeps sessions elsewhere: empty that store yourself, then rerun with SESSION_DRIVER=database.");
        }

        $mysql = DB::connection()->getDriverName() === 'mysql';

        // First, so a rule this cannot apply refuses with nothing changed.
        $children = $mysql ? $this->foreignKeysOntoTargets() : [];

        // Before the targets, so a store it cannot reach stops it with only sessions gone; again after them, for a sign-in between.
        $this->emptySessionStore();

        UpgradeState::updateOrCreate(['step_key' => self::RESET_KEY], ['status' => UpgradeState::STATUS_RUNNING, 'started_at' => now()]);

        if ($mysql && in_array('files', $this->targetTables(), true)) {
            (new FileBinMigration)->dropForeignKey();
        }

        if ($mysql) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        }

        try {
            // Not step targets: a link issued on the site being overwritten must not register into the upgraded one.
            DB::table('admin_role_invites')->delete();
            DB::table('registration_tokens')->delete();

            foreach ($this->targetTables() as $table) {
                DB::table($table)
                    // A run that fails after the reset must not leave a site that held administrators looking empty to openpne:setup.
                    ->when($table === 'sns_settings', fn ($rows) => $rows->where('key', '!=', SetupCommand::ADMIN_USERS_DROPPED_KEY))
                    ->delete();
            }

            $this->clearRowsNamingTargets($children);
            $this->emptySessionStore();
        } finally {
            if ($mysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        UpgradeState::query()->delete();
        $report->line('Reset: cleared upgrade state and target tables.');
    }

    /**
     * The walk inserts OpenPNE 3's rows under their own ids, so a row left outside the targets would
     * bind its passkey or token to whoever holds that id there. With MySQL's checks off
     * InnoDB applies no delete rule, so $children's are applied here (SQLite's ran with the deletes).
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $children
     */
    private function clearRowsNamingTargets(array $children): void
    {
        foreach ($children as [$table, $column, $rule]) {
            $rows = DB::table($table)->whereNotNull($column);
            $rule === 'SET NULL' ? $rows->update([$column => null]) : $rows->delete();
        }

        // The front page's past issues name their stories by id alone, and would hold back the upgraded site's stories that take those ids.
        DB::table('home_issue_items')->delete();
        DB::table('home_issues')->delete();
        DB::table('on_this_day_omissions')->delete();
        // No cascade runs while the foreign keys are off, and nothing else names these.
        DB::table('poll_options')->delete();

        foreach (self::MEMBER_OWNED_TABLES as $table) {
            DB::table($table)->delete();
        }
    }

    private function emptySessionStore(): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table((string) config('session.table'))->delete();
        }
    }

    /** @return list<array{0: string, 1: string, 2: string}> table, column and delete rule of each foreign key from outside the targets onto one */
    private function foreignKeysOntoTargets(): array
    {
        $targets = $this->targetTables();
        $children = [];

        foreach (DB::select(
            'select rc.constraint_schema as s, rc.constraint_schema = rc.unique_constraint_schema as here, kcu.table_name as t, kcu.column_name as c, rc.referenced_table_name as p, rc.delete_rule as r
               from information_schema.referential_constraints rc
               join information_schema.key_column_usage kcu
                 on kcu.constraint_schema = rc.constraint_schema and kcu.constraint_name = rc.constraint_name and kcu.table_name = rc.table_name
              where rc.unique_constraint_schema = ?',
            [DB::connection()->getDatabaseName()],
        ) as $fk) {
            // MySQL compares the names, which lower_case_table_names may have folded.
            $here = (bool) $fk->here;
            // file_bin's key onto files is dropped instead, since no step owns the BLOBs.
            if (! in_array($fk->p, $targets, true) || ($here && (in_array($fk->t, $targets, true) || $fk->t === 'file_bin'))) {
                continue;
            }
            if (! $here) {
                throw new RuntimeException("`{$fk->s}`.`{$fk->t}`.`{$fk->c}` in another database refers to the upgrade target `{$fk->p}`, which a reset cannot reach.");
            }
            if (! in_array($fk->r, ['CASCADE', 'SET NULL'], true)) {
                throw new RuntimeException("`{$fk->t}`.`{$fk->c}` refers to the upgrade target `{$fk->p}` with ON DELETE {$fk->r}, which a reset cannot apply.");
            }
            $children[] = [$fk->t, $fk->c, $fk->r];
        }

        return $children;
    }

    /**
     * @param  array{refused: array<string, int>, dangling: array<string, int>}  $found
     * @return list<string>
     */
    private static function memberReferenceErrors(array $found): array
    {
        $errors = [];
        foreach ($found['refused'] as $reference => $rows) {
            $errors[] = SourcePreflight::inactiveMemberReferenceMessage($reference, $rows);
        }
        foreach ($found['dangling'] as $reference => $rows) {
            $errors[] = SourcePreflight::danglingMemberReferenceMessage($reference, $rows);
        }

        return $errors;
    }

    /**
     * The install-written tables among this run's targets that already hold rows.
     *
     * @return list<string>
     */
    public function installedTargetTables(): array
    {
        return array_values(array_filter(
            array_intersect(self::INSTALL_TABLES, $this->targetTables()),
            static fn (string $table): bool => DB::table($table)->exists(),
        ));
    }

    public static function installedTargetMessage(string $table): string
    {
        return "the new site's table `{$table}` already holds rows (a new-site install writes them: openpne:install, a registration such as the one openpne:admin:invite leads to, or opening the admin Banner page); the upgrade needs the schema `php artisan migrate` alone creates. Restore it fresh, or rerun with --force-restart, which empties every target table first.";
    }

    /** @return list<string> distinct step target tables in reverse run order (FK-safe delete order). */
    public function targetTables(): array
    {
        $tables = [];

        foreach (array_reverse($this->steps()) as $step) {
            $tables[$step->targetTable()] = true;
        }

        return array_keys($tables);
    }

    private function runStep(string $key, string $sql, string $definition, RunReport $report): bool
    {
        $report->started($key);

        try {
            $affected = DB::transaction(function () use ($key, $sql, $definition): int {
                $state = UpgradeState::updateOrCreate(['step_key' => $key], [
                    'status' => UpgradeState::STATUS_RUNNING,
                    'started_at' => now(),
                    'finished_at' => null,
                    'rows_affected' => null,
                    'error' => null,
                ]);

                $affected = DB::affectingStatement($sql);

                $state->update([
                    'status' => UpgradeState::STATUS_COMPLETED,
                    'rows_affected' => $affected,
                    'finished_at' => now(),
                    'metadata' => ['definition' => $definition],
                ]);

                return $affected;
            });

            $report->done($key, "{$affected} rows", $affected);

            return true;
        } catch (Throwable $e) {
            // The transaction rolled back the partial copy and the running checkpoint; record the
            // failure outside it so a resume sees this step as failed and the earlier ones as done.
            $message = RunReport::failureMessage($e);
            // rescue: a checkpoint write a dropped connection refuses must not move the FAIL off this step.
            rescue(static fn () => UpgradeState::updateOrCreate(['step_key' => $key], [
                'status' => UpgradeState::STATUS_FAILED,
                'error' => $message,
                'finished_at' => now(),
            ]));

            report($e);
            $report->failed($key, $message, $e);

            return false;
        }
    }

    private function checkpointDefinition(string $key): mixed
    {
        return UpgradeState::query()->where('step_key', $key)->first()?->metadata['definition'] ?? null;
    }

    private function isCompleted(string $key): bool
    {
        return UpgradeState::query()
            ->where('step_key', $key)
            ->where('status', UpgradeState::STATUS_COMPLETED)
            ->exists();
    }

    /** @return list<UpgradeStep> */
    private function steps(): array
    {
        return $this->steps ?? StepRegistry::all();
    }

    /** @param  class-string<UpgradeStep>  $class */
    private function hasStep(string $class): bool
    {
        foreach ($this->steps() as $step) {
            if ($step instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> distinct step source (FROM) tables in run order */
    public function sourceTables(): array
    {
        return array_values(array_unique(array_map(static fn (UpgradeStep $s): string => $s->sourceTable(), $this->steps())));
    }

    private function readsSourceTable(string $table): bool
    {
        foreach ($this->steps() as $step) {
            if ($step->sourceTable() === $table) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function readSourceTables(): array
    {
        $tables = [];
        foreach ($this->steps() as $step) {
            $tables = array_merge($tables, $step->readSourceTables());
        }

        return array_values(array_unique($tables));
    }
}
