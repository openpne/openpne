<?php

namespace App\Upgrade\Steps;

use App\Upgrade\Column;
use App\Upgrade\SourceLocale;
use App\Upgrade\SourceRef;
use App\Upgrade\TermValue;
use App\Upgrade\UpgradeStep;

/**
 * OpenPNE 3 `sns_term` + `sns_term_translation` → OpenPNE `term_overrides`, name for name and value
 * for value, so a migrated site keeps the wording its members know even where OpenPNE ships a new
 * default (docs/internals/upgrade.md, "Terms"). Only the PC application's rows, and only a value the
 * admin page could hold (TermValue).
 */
class TermOverrideUpgrade extends UpgradeStep
{
    public const APPLICATION = 'pc_frontend';

    /**
     * The names stock OpenPNE 3 seeds, each a `lang/{locale}/terms.php` key filling the same slot on
     * both sides (`post_activity` is the posting button's label, a verb); `diary` / `topic` are
     * additions since OpenPNE 3 with no source row.
     */
    public const SOURCE_NAMES = ['friend', 'my_friend', 'community', 'nickname', 'activity', 'post_activity'];

    protected string $source = 'sns_term_translation';

    protected string $target = 'term_overrides';

    public function columns(): array
    {
        return [
            'name' => Column::expr(self::nameSelect(), uses: ['id']),
            'locale' => Column::expr(SourceLocale::foldExpr(), uses: ['lang']),
            'value' => Column::expr(TermValue::trimmedExpr('`value`'), uses: ['value']),
        ];
    }

    public function filter(): ?string
    {
        return sprintf(
            '`value` IS NOT NULL AND %s AND `id` IN (SELECT `id` FROM %s WHERE `application` = \'%s\' AND `name` IN (%s))',
            TermValue::carriedExpr('`value`'),
            SourceRef::table('sns_term'),
            self::APPLICATION,
            implode(', ', array_map(static fn (string $name): string => "'{$name}'", self::SOURCE_NAMES)),
        );
    }

    public function filterColumns(): array
    {
        return ['id', 'value'];
    }

    public function targetFilter(): ?string
    {
        return sprintf('`name` IN (%s)', implode(', ', array_map(static fn (string $name): string => "'{$name}'", self::SOURCE_NAMES)));
    }

    /** The OpenPNE 3 term name of the translation row, correlated on the FROM alias. */
    public static function nameSelect(): string
    {
        return '(SELECT `t`.`name` FROM '.SourceRef::table('sns_term').' `t` WHERE `t`.`id` = `sns_term_translation`.`id`)';
    }
}
