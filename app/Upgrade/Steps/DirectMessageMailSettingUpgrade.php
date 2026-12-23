<?php

namespace App\Upgrade\Steps;

use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Upgrade\Column;
use App\Upgrade\RowMatch;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;

/**
 * A '0' in the kind's own key turns its mail off as for every kind, and so does one in TEMPLATE_GATE,
 * which OpenPNE 3's stock form wrote and opMailSend read before any new-message mail, friends-only too.
 * Both subclasses can read the same gate row, so `id` is left to the target.
 */
abstract class DirectMessageMailSettingUpgrade extends UpgradeStep
{
    public const TEMPLATE_GATE = 'is_send_pc_notifyNewMessage_mail';

    protected string $source = 'member_config';

    protected string $target = 'member_notification_settings';

    abstract public function kind(): NotificationKind;

    /** @return list<NotificationKind> the kinds whose mail key the subclasses import instead of MemberNotificationSettingUpgrade */
    public static function kinds(): array
    {
        return [NotificationKind::DirectMessageNew, NotificationKind::DirectMessageNewOnlyFriends];
    }

    public function columns(): array
    {
        return [
            'member_id' => Column::source('member_id'),
            'kind' => Column::expr(sprintf("'%s'", $this->kind()->value)),
            'channel' => Column::expr(sprintf("'%s'", NotificationChannel::Mail->value)),
            'is_enabled' => Column::expr(sprintf(
                "CASE WHEN `value` = '0' THEN 0 WHEN CAST(%s AS BINARY) = '0' THEN 0 ELSE 1 END",
                $this->latestGate('value'),
            ), uses: ['value', 'member_id']),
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
        $own = $this->kind()->op3ConfigName(NotificationChannel::Mail);
        $source = SourceRef::table('member_config');

        return "(`name` = '{$own}' AND `id` = (SELECT MAX(`m2`.`id`) FROM {$source} `m2`"
            .' WHERE `m2`.`member_id` = `member_config`.`member_id` AND `m2`.`name` = `member_config`.`name`))'
            ." OR (`name` = '".self::TEMPLATE_GATE."' AND `id` = {$this->latestGate('id')} AND CAST(`value` AS BINARY) = '0'"
            ." AND NOT EXISTS (SELECT 1 FROM {$source} `k` WHERE `k`.`member_id` = `member_config`.`member_id` AND `k`.`name` = '{$own}'))";
    }

    /** Byte-exact in name and, at the callers, in value: OpenPNE 3 read the gate as a PHP array key and cast the value to bool, so `'0 '` kept it open. */
    private function latestGate(string $column): string
    {
        return sprintf(
            "(SELECT `g`.`%s` FROM %s `g` WHERE `g`.`member_id` = `member_config`.`member_id` AND `g`.`name` = '%s' AND CAST(`g`.`name` AS BINARY) = '%s' ORDER BY `g`.`id` DESC LIMIT 1)",
            $column,
            SourceRef::table('member_config'),
            self::TEMPLATE_GATE,
            self::TEMPLATE_GATE,
        );
    }

    public function filterColumns(): array
    {
        return ['name', 'value', 'id', 'member_id'];
    }

    public function memberRefs(): array
    {
        return ['member_id'];
    }

    public function targetFilter(): ?string
    {
        return sprintf("`kind` = '%s' AND `channel` = '%s'", $this->kind()->value, NotificationChannel::Mail->value);
    }

    public function targetDefaults(): array
    {
        return ['id'];
    }

    public function gaps(): array
    {
        return [
            'value_datetime' => 'OpenPNE 3 datetime-typed config value; the migrated settings are boolean flags stored in `is_enabled`.',
            'name_value_hash' => 'OpenPNE 3 search hash for unique-config lookups; the typed settings store does not need it.',
        ];
    }
}
