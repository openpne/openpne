<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Features\Auth\RegistrationMode;
use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RegistrationModeSelection;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\SnsSettingUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class RegistrationModeSelectionTest extends UpgradeSqlTestCase
{
    /** @var list<string> */
    private array $out = [];

    protected function sourceTables(): array
    {
        // `plugin` beside it: the preflight requires it of every run reading sns_config (the theme pass).
        return ['sns_config', 'plugin'];
    }

    public function test_a_source_without_either_row_is_invite_only(): void
    {
        $this->assertTrue($this->runPass());

        $this->assertSame('invite', $this->stored());
        $this->assertStringContainsString('DONE registration_mode_selection: registration_mode = invite (enable_registration: no row, op_auth_MailAddress_plugin_invite_mode: no row) (', implode("\n", $this->out));
        $this->assertSame(1, UpgradeState::query()->where('step_key', RegistrationModeSelection::KEY)->where('status', UpgradeState::STATUS_COMPLETED)->value('rows_affected'));
    }

    public function test_invitations_not_allowed_is_admin_invite_only_and_the_report_names_both_rows(): void
    {
        $this->seedConfig('enable_registration', '2');
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '0');
        $this->seedConfig('invite_mode', '2');

        $this->assertTrue($this->runPass());

        $this->assertSame('admin_only', $this->stored());
        $this->assertStringContainsString('registration_mode = admin_only (enable_registration: "2", op_auth_MailAddress_plugin_invite_mode: "0")', implode("\n", $this->out));
    }

    public function test_a_suspended_site_is_closed_and_registration_without_invitation_is_open(): void
    {
        $this->seedConfig('enable_registration', '0');
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        $this->assertTrue($this->runPass());
        $this->assertSame('closed', $this->stored());

        UpgradeState::query()->delete();
        $this->seedConfig('enable_registration', null);
        $this->assertTrue($this->runPass());
        $this->assertSame('open', $this->stored());
        $this->assertStringContainsString('(enable_registration: NULL, op_auth_MailAddress_plugin_invite_mode: "2")', implode("\n", $this->out));
    }

    public function test_the_runner_writes_the_mode_after_the_settings_step(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '0');

        [$ok, $output] = $this->upgrade(new RunOptions);

        $this->assertTrue($ok, $output);
        $this->assertSame('admin_only', $this->stored());
        $this->assertStringContainsString('DONE registration_mode_selection: registration_mode = admin_only', $output);
    }

    public function test_the_runner_dry_run_plans_the_mode_and_writes_nothing(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');

        [$ok, $output] = $this->upgrade(new RunOptions(dryRun: true));

        $this->assertTrue($ok, $output);
        $this->assertStringContainsString('PLAN would set registration_mode=open from', $output);
        $this->assertNull($this->stored());
    }

    public function test_the_runner_skips_the_passes_after_a_failed_step(): void
    {
        $this->seedConfig('sns_name', 'Example');
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        DB::unprepared("CREATE TRIGGER refuse_sns_name BEFORE INSERT ON `sns_settings` FOR EACH ROW BEGIN IF NEW.`key` = 'sns_name' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'step refused'; END IF; END");

        try {
            [$ok, $output] = $this->upgrade(new RunOptions);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_sns_name');
        }

        $this->assertFalse($ok, $output);
        $this->assertNull($this->stored());
        $this->assertStringNotContainsString('registration_mode_selection', $output);
    }

    public function test_the_runner_force_restart_dry_run_plans_over_a_completed_checkpoint(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        $this->assertTrue($this->runPass());
        DB::table('sns_settings')->where('key', 'registration_mode')->update(['value' => 'closed']);

        [$ok, $output] = $this->upgrade(new RunOptions(dryRun: true, forceRestart: true));

        $this->assertTrue($ok, $output);
        $this->assertStringContainsString('PLAN would set registration_mode=open from', $output);
        $this->assertSame('closed', $this->stored());
    }

    public function test_a_name_differing_only_in_case_or_a_trailing_space_is_ignored(): void
    {
        // utf8mb3_unicode_ci returns these rows for the exact names; OpenPNE 3 looked them up in PHP arrays.
        $this->seedConfig('Enable_Registration', '0');
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode ', '0');
        DB::table('plugin')->insert(['name' => 'OPAUTHMAILADDRESSPLUGIN', 'is_enabled' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTrue($this->runPass());

        $this->assertSame('invite', $this->stored());
    }

    public function test_a_mail_address_login_switched_off_takes_admin_invite_only_with_a_warning(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        DB::table('plugin')->insert(['name' => 'opAuthMailAddressPlugin', 'is_enabled' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTrue($this->runPass());

        $this->assertSame('admin_only', $this->stored());
        $this->assertStringContainsString('op_auth_MailAddress_plugin_invite_mode: "2", opAuthMailAddressPlugin: off)', implode("\n", $this->out));
        $this->assertContains('WARN '.RegistrationModeSelection::W_UNREADABLE.': '.RegistrationModeSelection::mailLoginOffMessage('opAuthMailAddressPlugin: off', RegistrationMode::AdminOnly), $this->out);

        UpgradeState::query()->delete();
        $this->out = [];
        DB::table('plugin')->update(['is_enabled' => 1]);
        $this->assertTrue($this->runPass());
        $this->assertSame('open', $this->stored());
        $this->assertSame([], array_filter($this->out, static fn (string $line): bool => str_starts_with($line, 'WARN')));
    }

    public function test_a_mail_address_login_off_on_pc_takes_admin_invite_only(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        $this->seedConfig('op_auth_MailAddress_plugin_enable_pc', '0');

        $this->assertTrue($this->runPass());

        $this->assertSame('admin_only', $this->stored());
        $this->assertStringContainsString('op_auth_MailAddress_plugin_invite_mode: "2", op_auth_MailAddress_plugin_enable_pc: "0")', implode("\n", $this->out));
        $this->assertContains('WARN '.RegistrationModeSelection::W_UNREADABLE.': '.RegistrationModeSelection::mailLoginOffMessage('op_auth_MailAddress_plugin_enable_pc: "0"', RegistrationMode::AdminOnly), $this->out);
    }

    public function test_an_existing_row_is_overwritten_with_the_openpne3_value(): void
    {
        DB::table('sns_settings')->insert(['key' => 'registration_mode', 'value' => 'open']);
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '0');

        $this->assertTrue($this->runPass());

        $this->assertSame('admin_only', $this->stored());
        $this->assertSame(1, DB::table('sns_settings')->where('key', 'registration_mode')->count());
    }

    public function test_a_value_openpne3_never_writes_takes_the_narrower_mode_with_a_warning(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', "3\n");

        $this->assertTrue($this->runPass());

        $this->assertSame('admin_only', $this->stored());
        $this->assertContains('WARN '.RegistrationModeSelection::W_UNREADABLE.': '.RegistrationModeSelection::unreadableMessage('op_auth_MailAddress_plugin_invite_mode', "3\n", RegistrationMode::AdminOnly), $this->out);
        $this->assertStringContainsString('op_auth_MailAddress_plugin_invite_mode = "3\n" is not', implode("\n", $this->out));
    }

    public function test_skips_unless_the_run_owns_the_settings_table_and_after_a_completed_checkpoint(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '0');

        $this->assertTrue((new RegistrationModeSelection)->run(['members'], '', null, $this->collector()));
        $this->assertNull($this->stored());

        $this->assertTrue($this->runPass());
        DB::table('sns_settings')->where('key', 'registration_mode')->update(['value' => 'closed']);
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        $this->assertTrue($this->runPass());

        $this->assertContains('SKIP registration_mode_selection: already completed', $this->out);
        $this->assertSame('closed', $this->stored());
    }

    public function test_the_dry_run_plan_names_the_mode_and_writes_nothing(): void
    {
        $this->seedConfig('op_auth_MailAddress_plugin_invite_mode', '2');
        $this->seedConfig('enable_registration', 'x');

        (new RegistrationModeSelection)->plan('', null, false, $this->collector());

        $this->assertContains("PLAN would set registration_mode=closed from OpenPNE 3's enable_registration: \"x\", op_auth_MailAddress_plugin_invite_mode: \"2\".", $this->out);
        $this->assertContains('WARN '.RegistrationModeSelection::W_UNREADABLE.': '.RegistrationModeSelection::unreadableMessage('enable_registration', 'x', RegistrationMode::Closed), $this->out);
        $this->assertNull($this->stored());
        $this->assertSame(0, UpgradeState::query()->count());

        $this->assertTrue($this->runPass());
        $this->out = [];
        (new RegistrationModeSelection)->plan('', null, false, $this->collector());
        $this->assertSame(['PLAN would leave registration_mode as it is (set by an earlier run).'], $this->out);
    }

    /** @return array{bool, string} */
    private function upgrade(RunOptions $options): array
    {
        $lines = [];
        $ok = (new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]))->run($options, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        return [$ok, implode("\n", $lines)];
    }

    private function runPass(): bool
    {
        return (new RegistrationModeSelection)->run(['sns_settings'], '', null, $this->collector());
    }

    private function collector(): RunReport
    {
        return new RunReport(function (string $line): void {
            $this->out[] = $line;
        });
    }

    private function stored(): ?string
    {
        return DB::table('sns_settings')->where('key', 'registration_mode')->value('value');
    }

    private function seedConfig(string $name, ?string $value): void
    {
        DB::table('sns_config')->updateOrInsert(['name' => $name], ['value' => $value]);
    }
}
