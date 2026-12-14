<?php

namespace App\Upgrade\Runner;

use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\SnsSettingUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * The sns_config rows the settings step leaves out on purpose, or copies though OpenPNE 3 may not
 * have applied them, each reported with what applies instead. Reads source tables the structural
 * preflight guards, so it runs only after that verdict and only when a step's source table is sns_config.
 */
final class UncopiedSettingsNotice
{
    public const ENV = 'OPENPNE_IMAGE_MAX_UPLOAD_KB';

    public const IMAGE_MAX_FILESIZE = 'image_max_filesize';

    public const W_SETTING_IN_ENV = 'W-SETTING-IN-ENV';

    public const W_SETTING_UNREADABLE = 'W-SETTING-UNREADABLE';

    public const W_SETTING_NULL = 'W-SETTING-NULL';

    public const W_SETTING_IGNORED_BY_PLUGIN = 'W-SETTING-IGNORED-BY-PLUGIN';

    public const W_SETTING_PLUGIN_UNRECORDED = 'W-SETTING-PLUGIN-UNRECORDED';

    /** @return list<Warning> */
    public function inspect(string $sourcePrefix, ?string $sourceDatabase): array
    {
        $table = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'sns_config');

        return array_merge($this->imageMaxFilesize($table), $this->nullValues($table), $this->unreadUnderPlugin($sourcePrefix, $sourceDatabase));
    }

    /** @return array<string, string> the .env lines the notices ask for, as KEY => value */
    public function envHints(string $sourcePrefix, ?string $sourceDatabase): array
    {
        $kilobytes = $this->imageMaxFilesizeKilobytes(InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'sns_config'));

        return $kilobytes === null ? [] : [self::ENV => (string) $kilobytes];
    }

    private function imageMaxFilesizeKilobytes(string $table): ?int
    {
        $rows = DB::select('select `value` from '.$table.' where `name` = ? limit 1', [self::IMAGE_MAX_FILESIZE]);

        return $rows === [] || $rows[0]->value === null ? null : self::kilobytes((string) $rows[0]->value);
    }

    /** @return list<Warning> */
    private function imageMaxFilesize(string $table): array
    {
        $rows = DB::select('select `value` from '.$table.' where `name` = ? limit 1', [self::IMAGE_MAX_FILESIZE]);

        // A NULL value went through opConfig::get in OpenPNE 3, so it read as the default, like no row.
        if ($rows === [] || $rows[0]->value === null) {
            return [];
        }

        $value = (string) $rows[0]->value;
        $kilobytes = self::kilobytes($value);

        return [$kilobytes === null
            ? new Warning(self::W_SETTING_UNREADABLE, "sns_config image_max_filesize = {$value} is not copied and could not be read as a size; set ".self::ENV.' yourself (per file, kilobytes).')
            : new Warning(self::W_SETTING_IN_ENV, "sns_config image_max_filesize = {$value} is not copied; to keep it, set ".self::ENV."={$kilobytes} in .env (per file, kilobytes)."),
        ];
    }

    /** @return list<Warning> */
    private function nullValues(string $table): array
    {
        $keys = (new SnsSettingUpgrade)->leftOutWhenNull();

        if ($keys === []) {
            return [];
        }

        $names = array_keys($keys);
        $bindings = [];
        foreach ($names as $name) {
            array_push($bindings, $name, $name);
        }

        // Built from the same names as the IN, the ELSE-less CASE resolves every returned row's spelling under
        // the column's collation (case-insensitive, PAD SPACE), the comparison the step's own name CASE copies by.
        $rows = DB::select(
            'select `name`, CASE `name` '.str_repeat('WHEN ? THEN ? ', count($names)).'END as `canonical` from '.$table
            .' where `value` is null and `name` in ('.implode(', ', array_fill(0, count($names), '?')).') order by `name`',
            [...$bindings, ...$names],
        );

        return array_map(static fn (object $row): Warning => new Warning(self::W_SETTING_NULL, self::nullValueMessage($row->name, $keys[$row->canonical])), $rows);
    }

    /**
     * The off-reading rows of the keys whose plugin ignored them: left out where the plugin shows
     * enabled, copied but ambiguous where it has no `plugin` row.
     *
     * @return list<Warning>
     */
    private function unreadUnderPlugin(string $sourcePrefix, ?string $sourceDatabase): array
    {
        $table = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'sns_config');
        $compiler = new InsertSelectCompiler;
        $warnings = [];
        foreach ((new SnsSettingUpgrade)->unreadUnderPlugin() as $stored => $plugin) {
            $key = SnsSettingKey::from($stored);
            $shapes = [
                self::W_SETTING_IGNORED_BY_PLUGIN => [SnsSettingUpgrade::pluginOnClause($key, $plugin), "sns_config `%s` = '%s' is not copied: the `plugin` table shows %s enabled, and its own screens and API did not read the setting (only its feature-phone screens did). `%s` keeps its default here ('%s'). If the plugin had been removed from OpenPNE 3's disk, members could not post there: change it in the admin settings."],
                self::W_SETTING_PLUGIN_UNRECORDED => [SnsSettingUpgrade::pluginUnrecordedClause($key, $plugin), "sns_config `%s` = '%s' is copied, but the source has no `plugin` row for %s, so whether it was enabled is not known. Its own screens and API did not read the setting: if it was installed and enabled, members could post there, and `%s` should be set to '%s' in the admin settings."],
            ];
            foreach ($shapes as $code => [$clause, $message]) {
                $clause = $compiler->resolveSourceRefs($clause, $sourcePrefix, $sourceDatabase);
                foreach (DB::select('select `name`, `value` from '.$table.' where `value` is not null and '.$clause.' order by `name`') as $row) {
                    if ($key->decode((string) $row->value) === $key->default()) {
                        continue;
                    }
                    $warnings[] = new Warning($code, sprintf($message, $row->name, $row->value, $plugin, $key->value, $key->encode($key->default())));
                }
            }
        }

        return $warnings;
    }

    private static function nullValueMessage(string $name, SnsSettingKey $key): string
    {
        if (($op3Default = $key->op3FormDefault()) !== null) {
            return sprintf(
                "sns_config `%s` is NULL and is not copied: OpenPNE 3 read its default there, and `%s` lands on that default here ('%s') unless a row is already set.",
                $name,
                $key->value,
                $op3Default,
            );
        }

        return sprintf(
            "sns_config `%s` is NULL and is not copied: OpenPNE 3 read its default there, and `%s` keeps its default here ('%s').",
            $name,
            $key->value,
            $key->encode($key->default()),
        );
    }

    /** OpenPNE 3 opValidatorImageFile scaled a trailing K or M and cast anything else to bytes; the other shapes are refused here rather than guessed. */
    public static function kilobytes(string $value): ?int
    {
        if (! preg_match('/^\s*(\d+)\s*([kKmM]?)\s*$/', $value, $m)) {
            return null;
        }

        $number = (int) $m[1];

        if ($number <= 0) {
            return null;
        }

        $bytes = match (strtoupper($m[2])) {
            'K' => $number * 1024,
            'M' => $number * 1024 * 1024,
            default => $number,
        };

        return (int) ceil($bytes / 1024);
    }
}
