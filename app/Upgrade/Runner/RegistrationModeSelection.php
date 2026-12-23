<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Features\Auth\RegistrationMode;
use App\Models\UpgradeState;
use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Post-walk pass writing `registration_mode` from the `sns_config` and `plugin` rows OpenPNE 3 decided
 * registration by, which no single-row copy can express. The invite mode is the mail-address
 * login's, so it is read only while OpenPNE 3 offered that login on PC.
 */
final class RegistrationModeSelection implements Phase
{
    public const VERSION = '1';

    public const KEY = 'registration_mode_selection';

    public const W_UNREADABLE = 'W-REGISTRATION-UNREADABLE';

    public const ENABLE_REGISTRATION = 'enable_registration';

    public const INVITE_MODE = 'op_auth_MailAddress_plugin_invite_mode';

    public const MAIL_AUTH_PLUGIN = 'opAuthMailAddressPlugin';

    public const MAIL_ENABLE_PC = 'op_auth_MailAddress_plugin_enable_pc';

    public static function unreadableMessage(string $name, ?string $value, RegistrationMode $mode): string
    {
        return "sns_config {$name} = ".self::quote($value)." is not a value OpenPNE 3's settings pages write; registration starts as {$mode->value}, the narrower reading. Check it on Settings > Registration settings.";
    }

    public static function mailLoginOffMessage(string $cause, RegistrationMode $mode): string
    {
        return "OpenPNE 3 did not offer the mail-address login on PC ({$cause}), so its invite mode is not the one the site used; registration starts as {$mode->value}, the narrower reading. Check it on Settings > Registration settings.";
    }

    /** @param  bool  $forceRestart  the real run resets the checkpoint first, so the plan must not honour it */
    public function plan(string $sourcePrefix, ?string $sourceDatabase, bool $forceRestart, RunReport $report): void
    {
        if (! $forceRestart && $this->completed()) {
            $report->line('PLAN would leave registration_mode as it is (set by an earlier run).');

            return;
        }

        [$rows, $mailPlugin] = $this->read($sourcePrefix, $sourceDatabase);
        [$mode, $unreadable] = self::decide($rows, $mailPlugin);

        $report->line("PLAN would set registration_mode={$mode->value} from OpenPNE 3's ".self::describe($rows, $unreadable).'.');
        $this->warn($rows, $mode, $unreadable, $report);
    }

    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return in_array('sns_settings', $targetTables, true) && in_array('sns_config', $sourceTables, true) ? [self::KEY] : [];
    }

    public function version(): string
    {
        return self::VERSION;
    }

    /** @param  list<string>  $targetTables  this run's step target tables (skip unless the run owns sns_settings) */
    public function run(array $targetTables, string $sourcePrefix, ?string $sourceDatabase, RunReport $report): bool
    {
        if (! in_array('sns_settings', $targetTables, true)) {
            return true;
        }

        if ($this->completed()) {
            $report->skipped(self::KEY, 'already completed');

            return true;
        }

        $report->started(self::KEY);

        try {
            UpgradeState::updateOrCreate(['step_key' => self::KEY], [
                'status' => UpgradeState::STATUS_RUNNING,
                'started_at' => now(),
                'finished_at' => null,
                'rows_affected' => null,
                'error' => null,
            ]);

            [$rows, $mailPlugin] = $this->read($sourcePrefix, $sourceDatabase);
            [$mode, $unreadable] = self::decide($rows, $mailPlugin);

            DB::transaction(function () use ($mode): void {
                DB::table('sns_settings')->updateOrInsert(
                    ['key' => SnsSettingKey::RegistrationMode->value],
                    ['value' => $mode->value],
                );

                UpgradeState::updateOrCreate(['step_key' => self::KEY], [
                    'status' => UpgradeState::STATUS_COMPLETED,
                    'rows_affected' => 1,
                    'finished_at' => now(),
                ]);
            });
        } catch (Throwable $e) {
            rescue(static fn () => UpgradeState::updateOrCreate(['step_key' => self::KEY], [
                'status' => UpgradeState::STATUS_FAILED,
                'error' => RunReport::failureMessage($e),
                'finished_at' => now(),
            ]));
            report($e);

            $report->failed(self::KEY, RunReport::failureMessage($e), $e);

            return false;
        }

        $report->done(self::KEY, "registration_mode = {$mode->value} (".self::describe($rows, $unreadable).')');
        $this->warn($rows, $mode, $unreadable, $report);

        return true;
    }

    /**
     * OpenPNE 3's opConfig::get gave `enable_registration` its default 3 on NULL, while SnsConfigTable::get gave the invite mode its default 1 only on a missing row.
     * Anything unreadable takes the narrower mode and is named in the second element.
     *
     * @param  array<string, ?string>  $rows  sns_config name => value; a missing key is a missing row
     * @return array{RegistrationMode, ?string}
     */
    public static function decide(array $rows, bool $mailPlugin = true): array
    {
        $registration = $rows[self::ENABLE_REGISTRATION] ?? null;
        if ($registration !== null && $registration !== '2' && $registration !== '3') {
            return [RegistrationMode::Closed, $registration === '0' || $registration === '1' ? null : self::ENABLE_REGISTRATION];
        }

        if (! $mailPlugin) {
            return [RegistrationMode::AdminOnly, self::MAIL_AUTH_PLUGIN];
        }

        // opAdaptableUser::getAuthModes() dropped an adapter whose enable_pc was PHP-falsy; a missing row was its default 1.
        if (array_key_exists(self::MAIL_ENABLE_PC, $rows) && in_array($rows[self::MAIL_ENABLE_PC], [null, '', '0'], true)) {
            return [RegistrationMode::AdminOnly, self::MAIL_ENABLE_PC];
        }

        if (! array_key_exists(self::INVITE_MODE, $rows)) {
            return [RegistrationMode::Invite, null];
        }

        return match ($rows[self::INVITE_MODE]) {
            null, '', '0' => [RegistrationMode::AdminOnly, null],
            '1' => [RegistrationMode::Invite, null],
            '2' => [RegistrationMode::Open, null],
            default => [RegistrationMode::AdminOnly, self::INVITE_MODE],
        };
    }

    /** @return array{RegistrationMode, ?string} decide() over the live source */
    public function expected(string $sourcePrefix, ?string $sourceDatabase): array
    {
        return self::decide(...$this->read($sourcePrefix, $sourceDatabase));
    }

    private function completed(): bool
    {
        return UpgradeState::query()->where('step_key', self::KEY)->where('status', UpgradeState::STATUS_COMPLETED)->exists();
    }

    /** @param  array<string, ?string>  $rows */
    private function warn(array $rows, RegistrationMode $mode, ?string $unreadable, RunReport $report): void
    {
        if ($unreadable === self::MAIL_AUTH_PLUGIN || $unreadable === self::MAIL_ENABLE_PC) {
            $report->warning(new Warning(self::W_UNREADABLE, self::mailLoginOffMessage(self::mailLoginCause($rows, $unreadable), $mode)));
        } elseif ($unreadable !== null) {
            $report->warning(new Warning(self::W_UNREADABLE, self::unreadableMessage($unreadable, $rows[$unreadable] ?? null, $mode)));
        }
    }

    /** @return array{array<string, ?string>, bool} the sns_config rows, and whether OpenPNE 3 kept the mail-address login on */
    private function read(string $sourcePrefix, ?string $sourceDatabase): array
    {
        $config = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'sns_config');
        $rows = [];
        // Keyed by the stored spelling, as OpenPNE 3's PHP lookup was: a case or trailing-space variant the source collation also returns reads as no row.
        foreach (DB::select('select `name`, `value` from '.$config.' where `name` in (?, ?, ?)', [self::ENABLE_REGISTRATION, self::INVITE_MODE, self::MAIL_ENABLE_PC]) as $row) {
            $rows[(string) $row->name] = $row->value === null ? null : (string) $row->value;
        }

        // OpenPNE 3 counted a plugin without a row as on.
        $mailPlugin = true;
        $plugin = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'plugin');
        foreach (DB::select('select `name`, `is_enabled` from '.$plugin.' where `name` = ?', [self::MAIL_AUTH_PLUGIN]) as $row) {
            if ($row->name === self::MAIL_AUTH_PLUGIN) {
                $mailPlugin = (bool) $row->is_enabled;
            }
        }

        return [$rows, $mailPlugin];
    }

    /** @param  array<string, ?string>  $rows */
    private static function describe(array $rows, ?string $unreadable): string
    {
        $described = implode(', ', array_map(
            static fn (string $name): string => $name.': '.(array_key_exists($name, $rows) ? self::quote($rows[$name]) : 'no row'),
            [self::ENABLE_REGISTRATION, self::INVITE_MODE],
        ));

        return $unreadable === self::MAIL_AUTH_PLUGIN || $unreadable === self::MAIL_ENABLE_PC
            ? $described.', '.self::mailLoginCause($rows, $unreadable)
            : $described;
    }

    /** @param  array<string, ?string>  $rows */
    private static function mailLoginCause(array $rows, string $unreadable): string
    {
        return $unreadable === self::MAIL_AUTH_PLUGIN
            ? self::MAIL_AUTH_PLUGIN.': off'
            : self::MAIL_ENABLE_PC.': '.self::quote($rows[self::MAIL_ENABLE_PC] ?? null);
    }

    private static function quote(?string $value): string
    {
        return $value === null ? 'NULL' : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
