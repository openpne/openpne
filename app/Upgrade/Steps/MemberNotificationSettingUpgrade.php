<?php

namespace App\Upgrade\Steps;

use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Upgrade\Column;
use App\Upgrade\RowMatch;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;

/**
 * Imports every kind's source key but the direct-message mail ones, an unwired kind included since
 * the upgrade is one-shot. '0' is the only opt-out (the source's fail-open default); the filter
 * keeps the latest row per (member_id, name), as member_config has no such unique.
 * OpenPNE 3 kept a switch per address: for a member whose mobile address becomes the email
 * (MemberUpgrade) the friend-accepted mail follows the mobile switch alone (on when never saved,
 * whatever the PC one says), the only stock mobile switch of a kind here. Everyone else keeps the
 * PC one, a member with no address at all included.
 */
class MemberNotificationSettingUpgrade extends UpgradeStep
{
    public const MOBILE_FRIEND_LINK_COMPLETE = 'is_send_mobile_friendLinkComplete_mail';

    protected string $source = 'member_config';

    protected string $target = 'member_notification_settings';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'member_id' => Column::source('member_id'),
            'kind' => Column::expr($this->kindCase(), uses: ['name']),
            'channel' => Column::expr($this->channelCase(), uses: ['name']),
            'is_enabled' => Column::expr("CASE `value` WHEN '0' THEN 0 ELSE 1 END", uses: ['value']),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    public function rowMatch(): RowMatch
    {
        return new RowMatch(ids: ['member_id'], names: ['kind', 'channel'], values: ['is_enabled']);
    }

    public function filter(): ?string
    {
        $names = implode(', ', array_map(
            static fn (array $pair): string => "'{$pair[0]->op3ConfigName($pair[1])}'",
            $this->pairs(),
        ));

        // Latest row per (member_id, name): collapse any KV duplicates to the most recently
        // written one so the (member_id, kind, channel) unique target never sees two rows.
        $config = SourceRef::table('member_config');
        $address = static fn (string $name): string => "COALESCE((SELECT `a`.`value` FROM {$config} `a` WHERE `a`.`member_id` = `member_config`.`member_id` AND `a`.`name` = '{$name}' ORDER BY `a`.`id` DESC LIMIT 1), '')";
        $mobileIsEmail = "{$address('pc_address')} = '' AND {$address('mobile_address')} <> ''";
        $pcName = NotificationKind::FriendLinkComplete->op3ConfigName(NotificationChannel::Mail);

        return "((`name` IN ({$names}) AND NOT (`name` = '{$pcName}' AND {$mobileIsEmail}))"
            ." OR (`name` = '".self::MOBILE_FRIEND_LINK_COMPLETE."' AND {$mobileIsEmail}))"
            .' AND `id` = (SELECT MAX(`m2`.`id`) FROM '.SourceRef::table('member_config').' `m2`'
            .' WHERE `m2`.`member_id` = `member_config`.`member_id` AND `m2`.`name` = `member_config`.`name`)';
    }

    public function filterColumns(): array
    {
        return ['name', 'id', 'member_id'];
    }

    public function memberRefs(): array
    {
        return ['member_id'];
    }

    public function gaps(): array
    {
        return [
            'value_datetime' => 'OpenPNE 3 datetime-typed config value; the migrated settings are boolean flags stored in `is_enabled`.',
            'name_value_hash' => 'OpenPNE 3 search hash for unique-config lookups; the typed settings store does not need it.',
        ];
    }

    /** `member_config.name` → the NotificationKind case value, built from the registry. */
    private function kindCase(): string
    {
        $whens = array_map(
            static fn (array $pair): string => sprintf("WHEN '%s' THEN '%s'", $pair[0]->op3ConfigName($pair[1]), $pair[0]->value),
            $this->pairs(),
        );
        $whens[] = sprintf("WHEN '%s' THEN '%s'", self::MOBILE_FRIEND_LINK_COMPLETE, NotificationKind::FriendLinkComplete->value);

        return 'CASE `name` '.implode(' ', $whens).' END';
    }

    /** `member_config.name` → the NotificationChannel case value, built from the registry. */
    private function channelCase(): string
    {
        $whens = array_map(
            static fn (array $pair): string => sprintf("WHEN '%s' THEN '%s'", $pair[0]->op3ConfigName($pair[1]), $pair[1]->value),
            $this->pairs(),
        );
        $whens[] = sprintf("WHEN '%s' THEN '%s'", self::MOBILE_FRIEND_LINK_COMPLETE, NotificationChannel::Mail->value);

        return 'CASE `name` '.implode(' ', $whens).' END';
    }

    /** Every row but the direct-message mail ones, which DirectMessageMailSettingUpgrade writes into the same table. */
    public function targetFilter(): ?string
    {
        return sprintf(
            "NOT (`channel` = '%s' AND `kind` IN (%s))",
            NotificationChannel::Mail->value,
            implode(', ', array_map(
                static fn (NotificationKind $kind): string => "'{$kind->value}'",
                DirectMessageMailSettingUpgrade::kinds(),
            )),
        );
    }

    /** @return list<array{0: NotificationKind, 1: NotificationChannel}> every (kind, channel) source key this step owns */
    private function pairs(): array
    {
        $pairs = [];
        foreach (NotificationKind::importableCases() as $kind) {
            foreach (NotificationChannel::cases() as $channel) {
                if ($channel === NotificationChannel::Mail && in_array($kind, DirectMessageMailSettingUpgrade::kinds(), true)) {
                    continue;
                }
                $pairs[] = [$kind, $channel];
            }
        }

        return $pairs;
    }
}
