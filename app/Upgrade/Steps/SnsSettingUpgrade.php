<?php

namespace App\Upgrade\Steps;

use App\Support\SnsSettingKey;
use App\Upgrade\Column;
use App\Upgrade\RowMatch;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;
use Illuminate\Support\Facades\DB;

/**
 * OpenPNE 3 `sns_config` → OpenPNE 4 `sns_settings`, for the keys SnsSettingKey::isMigratedFromOp3()
 * opts in (the name → key CASE derives from the registry, the filter also from unreadUnderPlugin()).
 */
class SnsSettingUpgrade extends UpgradeStep
{
    protected string $source = 'sns_config';

    protected string $target = 'sns_settings';

    public function columns(): array
    {
        return [
            'key' => Column::expr($this->keyCase(), uses: ['name']),
            'value' => Column::expr(sprintf("COALESCE(%s, '')", $this->valueCase() ?? '`value`'), uses: ['name', 'value']),
        ];
    }

    /**
     * Left out: the policies, which SitePolicyMarkdownTransform rewrites, and a switch that is off where
     * the source has no record of its plugin; the run asks the operator to review the first and choose
     * the second. Two values the site reads alike ('' and '0' for a switch) are the same.
     */
    public function rowMatch(): RowMatch
    {
        $chosenHere = array_map(
            static fn (string $key, string $plugin): string => sprintf(
                "(`key` = '%s' AND CAST(`value` AS BINARY) IN ('', '0') AND NOT EXISTS (SELECT 1 FROM %s AS `op3_plugin` WHERE `op3_plugin`.`name` = '%s'))",
                $key,
                SourceRef::table('plugin'),
                $plugin,
            ),
            array_keys($this->unreadUnderPlugin()),
            $this->unreadUnderPlugin(),
        );

        return new RowMatch(
            keys: ['key'],
            values: ['value'],
            where: sprintf(
                "`key` NOT IN ('%s', '%s') AND NOT (%s)",
                SnsSettingKey::UserAgreement->value,
                SnsSettingKey::PrivacyPolicy->value,
                implode(' OR ', $chosenHere),
            ),
            same: static function (object $source, object $target): bool {
                $key = SnsSettingKey::from($source->key);

                return $key->decode($source->value) === $key->decode($target->value);
            },
        );
    }

    public function filter(): ?string
    {
        $kept = array_filter($this->migratedKeys(), static fn (SnsSettingKey $key): bool => $key->op3NullValueIsKept());
        $nullRule = $kept === []
            ? '`value` IS NOT NULL'
            : sprintf('(`value` IS NOT NULL OR `name` IN (%s))', $this->nameList($kept));

        $filter = sprintf('`name` IN (%s) AND %s', $this->nameList(), $nullRule);
        $leftOut = array_map(
            static fn (string $key, string $plugin): string => self::pluginOnClause(SnsSettingKey::from($key), $plugin),
            array_keys($this->unreadUnderPlugin()),
            $this->unreadUnderPlugin(),
        );

        return $leftOut === [] ? $filter : $filter.' AND NOT ('.implode(' OR ', $leftOut).')';
    }

    /**
     * Migrated keys whose OpenPNE 3 plugin, while enabled, answered in place of the core screens and
     * API that read them, so the row is left out where the source shows that plugin enabled.
     *
     * @return array<string, string> stored key => plugin directory name
     */
    public function unreadUnderPlugin(): array
    {
        return [SnsSettingKey::TimelinePostingEnabled->value => PluginFeatureUpgrade::TIMELINE_PLUGIN];
    }

    /**
     * SQL boolean over an sns_config row: it is $key's and $plugin has a `plugin` row that is not
     * `is_enabled = 0`. Unlike PluginFeatureUpgrade, no row is not enough: OpenPNE 3 ran only plugins on
     * its disk, which neither shape proves, and a row at least shows the plugin was once installed.
     */
    public static function pluginOnClause(SnsSettingKey $key, string $plugin): string
    {
        return self::pluginRowClause($key, $plugin, 'EXISTS', ' AND `op3_plugin`.`is_enabled` <> 0');
    }

    public static function pluginUnrecordedClause(SnsSettingKey $key, string $plugin): string
    {
        return self::pluginRowClause($key, $plugin, 'NOT EXISTS', '');
    }

    private static function pluginRowClause(SnsSettingKey $key, string $plugin, string $exists, string $andRow): string
    {
        return sprintf(
            "(`name` = '%s' AND %s (SELECT 1 FROM %s AS `op3_plugin` WHERE `op3_plugin`.`name` = '%s'%s))",
            $key->op3SourceName(),
            $exists,
            SourceRef::table('plugin'),
            $plugin,
            $andRow,
        );
    }

    public function filterColumns(): array
    {
        return ['name', 'value'];
    }

    /**
     * The rows this step owns in a target it shares with the feature-flag steps. surface_mode falls
     * outside by construction: it is not migrated, the runner stamps it after the walk; the form-default
     * stamps fall inside.
     */
    public function targetFilter(): ?string
    {
        return sprintf('`key` IN (%s)', implode(', ', array_map(
            static fn (SnsSettingKey $key): string => "'{$key->value}'",
            $this->migratedKeys(),
        )));
    }

    /** @return array<string, string> stored key => OpenPNE 3 form default, for the migrated keys the runner stamps when the source has no copied row */
    public function op3FormDefaults(): array
    {
        $defaults = [];
        foreach ($this->migratedKeys() as $key) {
            if (($value = $key->op3FormDefault()) !== null) {
                $defaults[$key->value] = $value;
            }
        }

        return $defaults;
    }

    public function stampedTargetRows(string $qualifiedSource): int
    {
        $stamped = 0;
        foreach ($this->migratedKeys() as $key) {
            if ($key->op3FormDefault() === null) {
                continue;
            }
            $copied = DB::selectOne(
                "SELECT COUNT(*) AS n FROM {$qualifiedSource} WHERE `name` = ? AND `value` IS NOT NULL",
                [$key->op3SourceName()],
            );
            if ((int) $copied->n === 0) {
                $stamped++;
            }
        }

        return $stamped;
    }

    /** @return array<string, SnsSettingKey> OpenPNE 3 name => key, for the migrated keys whose NULL row the filter leaves out */
    public function leftOutWhenNull(): array
    {
        $keys = [];
        foreach ($this->migratedKeys() as $key) {
            if (! $key->op3NullValueIsKept()) {
                $keys[$key->op3SourceName()] = $key;
            }
        }

        return $keys;
    }

    public function gaps(): array
    {
        return [
            'id' => 'OpenPNE 3 sns_config surrogate key; sns_settings is keyed by the setting name (`key`), not a numeric id.',
        ];
    }

    /** @return list<SnsSettingKey> keys that opt into the OpenPNE 3 copy. */
    private function migratedKeys(): array
    {
        return array_values(array_filter(
            SnsSettingKey::cases(),
            static fn (SnsSettingKey $key): bool => $key->isMigratedFromOp3(),
        ));
    }

    /** @param  array<int, SnsSettingKey>|null  $keys  defaults to every migrated key */
    private function nameList(?array $keys = null): string
    {
        return implode(', ', array_map(
            static fn (SnsSettingKey $key): string => "'{$key->op3SourceName()}'",
            $keys ?? $this->migratedKeys(),
        ));
    }

    /** The stored value, rewritten only for a key with an op3ValueMap(); null when no migrated key has one. */
    private function valueCase(): ?string
    {
        $whens = [];
        foreach ($this->migratedKeys() as $key) {
            $map = $key->op3ValueMap();
            if ($map === null) {
                continue;
            }
            // Byte length beside the equality (PAD SPACE would equate '0 ' with '0'), so a padded code
            // copies verbatim and reads members-only; OpenPNE 3 read '4 ' as the web, the one deliberate narrowing.
            $inner = implode(' ', array_map(
                static fn (string $from, string $to): string => sprintf(
                    "WHEN `value` = '%s' AND LENGTH(`value`) = %d THEN '%s'",
                    $from,
                    strlen($from),
                    $to,
                ),
                array_keys($map),
                $map,
            ));
            $whens[] = sprintf("WHEN '%s' THEN CASE %s ELSE `value` END", $key->op3SourceName(), $inner);
        }

        return $whens === [] ? null : 'CASE `name` '.implode(' ', $whens).' ELSE `value` END';
    }

    /** `sns_config.name` → the SnsSettingKey case value (the stored `key`), built from the registry. */
    private function keyCase(): string
    {
        $whens = array_map(
            static fn (SnsSettingKey $key): string => sprintf("WHEN '%s' THEN '%s'", $key->op3SourceName(), $key->value),
            $this->migratedKeys(),
        );

        return 'CASE `name` '.implode(' ', $whens).' END';
    }
}
