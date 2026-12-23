<?php

namespace App\Upgrade\Steps;

use App\Support\SnsSettingKey;
use App\Upgrade\Column;
use App\Upgrade\RowMatch;
use App\Upgrade\UpgradeStep;

/**
 * Shared shape for the steps carrying OpenPNE 3's feature availability into `sns_settings`
 * (docs/internals/feature-toggles.md, "Upgrade"). An absent row means enabled on both sides, so only
 * a source row that switched something off is copied, always as the literal '0'.
 */
abstract class FeatureFlagUpgrade extends UpgradeStep
{
    protected string $target = 'sns_settings';

    public function columns(): array
    {
        return [
            'key' => $this->keyColumn(),
            'value' => Column::expr("'0'"),
        ];
    }

    public function rowMatch(): RowMatch
    {
        return new RowMatch(names: ['key'], values: ['value']);
    }

    /**
     * The rows this step owns in the shared target: its own keys, switched off. The '0' scope also
     * keeps the admin Features page out of the count — its first save materializes every key,
     * enabled ones included — and verify is the pre-switchover gate, so an operator disabling
     * something between the run and the check is outside its window.
     */
    public function targetFilter(): ?string
    {
        $keys = implode(', ', array_map(
            static fn (SnsSettingKey $key): string => "'{$key->value}'",
            $this->featureKeys(),
        ));

        return "`key` IN ({$keys}) AND `value` = '0'";
    }

    /** The `sns_settings.key` a matched source row becomes. */
    abstract protected function keyColumn(): Column;

    /** @return list<SnsSettingKey> every key this step can write */
    abstract protected function featureKeys(): array;
}
