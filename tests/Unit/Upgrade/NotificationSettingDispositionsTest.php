<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Upgrade\StepRegistry;
use App\Upgrade\Steps\DirectMessageMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewOnlyFriendsMailSettingUpgrade;
use App\Upgrade\Steps\GroupMemberUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use PHPUnit\Framework\TestCase;

/**
 * Pins the notification-related dispositions: the is_send_* member_config keys migrate to the
 * settings store, and community_member.is_receive_mail_pc is a documented drop (superseded by
 * the member-level catalog, not deferred work). Rewording either is a deliberate act.
 */
class NotificationSettingDispositionsTest extends TestCase
{
    public function test_member_config_notification_keys_point_at_the_settings_upgrade(): void
    {
        $dispositions = StepRegistry::memberConfigDispositions();

        // The family key is also what knownMemberConfigNames() expands, so it must stay a real key.
        $this->assertArrayHasKey(StepRegistry::MEMBER_CONFIG_NOTIFICATION_FAMILY, $dispositions);

        $disposition = $dispositions[StepRegistry::MEMBER_CONFIG_NOTIFICATION_FAMILY];
        $this->assertStringContainsString('member_notification_settings', $disposition);
        $this->assertStringContainsString('MemberNotificationSettingUpgrade', $disposition);
    }

    public function test_the_stock_mail_form_keys_are_disposed_of(): void
    {
        // OpenPNE 3's own mail-settings form writes these, so W-UNKNOWN-NAME must not blame a plugin for them.
        $dispositions = StepRegistry::memberConfigDispositions();

        $this->assertStringContainsString('DirectMessageMailSettingUpgrade', $dispositions[DirectMessageMailSettingUpgrade::TEMPLATE_GATE]);
        $this->assertStringStartsWith('Dropped:', $dispositions['is_send_pc_birthday_mail']);
        $this->assertStringStartsWith('Dropped:', $dispositions['is_send_mobile_birthday_mail']);
        $this->assertContains('is_send_mobile_friendLinkComplete_mail', StepRegistry::knownMemberConfigNames());
    }

    public function test_the_direct_message_mail_steps_run_after_the_generic_settings_step(): void
    {
        $order = array_flip(StepRegistry::classes());

        $this->assertGreaterThan($order[MemberNotificationSettingUpgrade::class], $order[DirectMessageNewMailSettingUpgrade::class]);
        $this->assertGreaterThan($order[MemberNotificationSettingUpgrade::class], $order[DirectMessageNewOnlyFriendsMailSettingUpgrade::class]);
    }

    public function test_is_receive_mail_pc_is_a_documented_drop(): void
    {
        $gap = (new GroupMemberUpgrade)->gaps()['is_receive_mail_pc'];

        $this->assertStringStartsWith('Dropped:', $gap);
        $this->assertStringContainsString('member_notification_settings', $gap);
        $this->assertStringContainsString('per-community granularity is not carried', $gap);
    }
}
