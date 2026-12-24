<?php

namespace Tests\Feature\Upgrade;

use App\Upgrade\SourceNameRegistry;
use Tests\TestCase;

class UpgradeMatrixCommandTest extends TestCase
{
    public function test_renders_targets_filters_and_gaps(): void
    {
        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('member_relationship')
            // The filter is what splits one source table across targets — it must be visible.
            ->expectsOutputToContain('Filter: `is_friend = 1 AND EXISTS')
            ->expectsOutputToContain('Filter: `is_friend_pre = 1`')
            ->expectsOutputToContain('Filter: `is_access_block = 1`')
            // Member credentials are now sourced from member_config (one unique token per line:
            // expectsOutputToContain matches each line to a single expectation, so overlapping
            // substrings on the same row would starve each other).
            ->expectsOutputToContain("'pc_address'") // email row's member_config subquery
            ->expectsOutputToContain('`community_message_unsubscribe_*` — Dropped:')
            ->expectsOutputToContain('`password`')   // password is a mapped column, not pending
            ->expectsOutputToContain('Accepted gaps:')
            // Source tables not driven by a standalone step must stay visible too.
            ->expectsOutputToContain('Source tables without a standalone step')
            ->expectsOutputToContain('`file_bin`');
    }

    public function test_renders_community_config_coverage(): void
    {
        // community_config is read by subquery (not a step), so its per-name coverage and the
        // is_pre split that decomposes community_member must be visible in the matrix.
        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('`community_config` name coverage')
            ->expectsOutputToContain('Filter: `is_pre = 0 AND id IN')
            ->expectsOutputToContain('Filter: `is_pre = 1 AND id IN')
            ->expectsOutputToContain('`register_policy`')
            // Stock topic-plugin config names stay accounted-for, not flagged as custom configs.
            ->expectsOutputToContain('`public_flag`')
            ->expectsOutputToContain('`topic_authority`')
            // The admin-invited family is listed under its prefix, since the matrix is where a dropped name is explained.
            ->expectsOutputToContain('`community_admin_invited_*` — Dropped:')
            ->expectsOutputToContain('`send_message_permission` — Dropped:')
            ->expectsOutputToContain('`community_member_position`');
    }

    public function test_lists_registered_names_with_their_package_disposition(): void
    {
        $registry = $this->app->make(SourceNameRegistry::class);
        $registry->recognise('member_config', 'op_vendor_token', 'Migrated by the vendor package.');
        $registry->recogniseFamily('community_config', 'op_vendor_flag_', 'Dropped by the vendor package.');
        $registry->recognise('notification_mail', 'pc_vendorDigest', 'Sent by the vendor package.');

        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('- `op_vendor_token` — Registered by an installed package: Migrated by the vendor package.')
            ->expectsOutputToContain('- `op_vendor_flag_*` — Registered by an installed package: Dropped by the vendor package.')
            ->expectsOutputToContain('- `pc_vendorDigest` — Registered by an installed package: Sent by the vendor package.');
    }

    public function test_renders_the_name_prefix_file_owners(): void
    {
        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('`file` rows owned through their name')
            ->expectsOutputToContain('- `/m{id}/…` — `member` {id}');
    }

    public function test_renders_notification_mail_coverage(): void
    {
        // notification_mail is stepped, but its name filter only carries the templates OpenPNE 4 sends, so
        // the step + the per-name disposition (why each other name is dropped) must both be visible.
        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('`notification_mail` → `mail_templates`')
            ->expectsOutputToContain('`notification_mail` name coverage')
            ->expectsOutputToContain('`pc_requestRegisterURL`')
            ->expectsOutputToContain('`pc_reissuedPassword`')
            ->expectsOutputToContain('`mobile_*`');
    }

    public function test_renders_sns_config_coverage(): void
    {
        $this->app->make(SourceNameRegistry::class)->recognise('sns_config', 'op_vendor_option', 'Migrated by the vendor package.');

        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('`sns_config` name coverage')
            ->expectsOutputToContain('`sns_name` — sns_settings[sns_name], SnsSettingUpgrade.')
            ->expectsOutputToContain('`is_allow_post_activity` — sns_settings[timeline_posting_enabled] (left out where the plugin table shows opTimelinePlugin enabled), SnsSettingUpgrade.')
            ->expectsOutputToContain('`Theme_used`')
            ->expectsOutputToContain('`*Plugin_revision`')
            ->expectsOutputToContain('`op_vendor_option` — Registered by an installed package: Migrated by the vendor package.');
    }

    public function test_renders_community_topic_board_and_image_steps(): void
    {
        // The topic board steps and their image-join steps must all appear (no silent drop).
        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('`community_topic` → `group_topics`')
            ->expectsOutputToContain('`community_topic_comment` → `group_topic_comments`')
            ->expectsOutputToContain('`community_topic_image` → `group_topic_images`')
            ->expectsOutputToContain('`community_topic_comment_image` → `group_topic_comment_images`');
    }

    public function test_renders_community_event_board_and_image_steps(): void
    {
        // The event board, comment, RSVP-pivot and image-join steps must all appear (no silent drop).
        $this->artisan('openpne:upgrade-matrix')
            ->assertSuccessful()
            ->expectsOutputToContain('`community_event` → `group_events`')
            ->expectsOutputToContain('`community_event_comment` → `group_event_comments`')
            ->expectsOutputToContain('`community_event_member` → `group_event_members`')
            ->expectsOutputToContain('`community_event_image` → `group_event_images`')
            ->expectsOutputToContain('`community_event_comment_image` → `group_event_comment_images`');
    }
}
