<?php

declare(strict_types=1);

namespace App\Database;

use App\Casts\CivilDate;

/**
 * Every column that says when something happens, which the database holds in UTC (docs/internals/runtime.md,
 * "Site timezone"). A new one is added here. One that goes stays listed: a site that updates across the move
 * to UTC still has it then.
 *
 * Not here: `group_calendar_entries.start_date`, `end_date` and `repeats_until`, `group_events.open_date`, `group_events.application_deadline`, `member_profiles.value_datetime`, `todos.due_date`
 * and `home_issues.issue_date` name a day ({@see CivilDate}), and `file_bin` holds two times that nothing
 * reads, in rows as large as the files.
 */
final class InstantColumns
{
    /** @var array<string, list<string>> */
    public const TABLES = [
        'admin_operations' => ['created_at'],
        'admin_role_invites' => ['created_at'],
        'ai_call_deliveries' => ['delivered_at', 'given_up_at'],
        'ai_call_destinations' => ['expires_at', 'paused_at', 'failed_at', 'created_at', 'updated_at'],
        'ai_calls' => ['created_at'],
        'ai_proposals' => ['expires_at', 'decided_at', 'created_at', 'updated_at'],
        'banner_images' => ['created_at', 'updated_at'],
        'banner_use_images' => ['created_at', 'updated_at'],
        'banners' => ['created_at', 'updated_at'],
        'diaries' => ['created_at', 'updated_at', 'link_card_synced_at'],
        'diary_comments' => ['created_at', 'updated_at', 'link_card_synced_at'],
        'direct_message_recipients' => ['read_at', 'recipient_deleted_at', 'recipient_purged_at', 'created_at', 'updated_at'],
        'direct_messages' => ['sender_deleted_at', 'sender_purged_at', 'created_at', 'updated_at'],
        'email_change_requests' => ['created_at'],
        'failed_jobs' => ['failed_at'],
        'files' => ['created_at', 'updated_at'],
        'friend_requests' => ['created_at'],
        'friendships' => ['created_at'],
        'gadgets' => ['created_at', 'updated_at'],
        'group_calendar_entries' => ['created_at', 'updated_at'],
        'group_categories' => ['created_at', 'updated_at'],
        'group_covers' => ['created_at', 'updated_at'],
        'group_event_comments' => ['created_at', 'updated_at', 'link_card_synced_at'],
        'group_event_members' => ['created_at', 'updated_at'],
        'group_event_non_members' => ['created_at', 'updated_at'],
        'group_event_slots' => ['created_at', 'updated_at'],
        'group_event_waits' => ['created_at', 'updated_at'],
        'group_events' => ['created_at', 'updated_at', 'link_card_synced_at', 'bumped_at', 'edited_at'],
        'group_join_requests' => ['created_at'],
        'group_members' => ['created_at', 'updated_at', 'talk_read_at'],
        'group_message_saves' => ['created_at'],
        'group_message_sends' => ['created_at'],
        'mcp_writes' => ['created_at'],
        'group_messages' => ['created_at', 'updated_at', 'link_card_synced_at', 'edited_at'],
        'group_topic_comments' => ['created_at', 'updated_at', 'link_card_synced_at'],
        'group_topics' => ['created_at', 'updated_at', 'link_card_synced_at', 'bumped_at', 'edited_at'],
        'groups' => ['created_at', 'updated_at'],
        'home_issue_items' => ['created_at', 'updated_at'],
        'home_issues' => ['window_start', 'published_at', 'created_at', 'updated_at'],
        'invite_links' => ['expires_at', 'created_at'],
        'link_cards' => ['fetched_at', 'expires_at', 'next_attempt_at', 'created_at', 'updated_at'],
        'mail_template_translations' => ['created_at', 'updated_at'],
        'mail_templates' => ['created_at', 'updated_at'],
        'member_blocks' => ['created_at'],
        'member_covers' => ['created_at', 'updated_at'],
        'member_images' => ['created_at', 'updated_at'],
        'member_notification_settings' => ['created_at', 'updated_at'],
        'member_preferences' => ['created_at', 'updated_at'],
        'member_profiles' => ['created_at', 'updated_at'],
        'member_uploads' => ['created_at'],
        'members' => ['email_verified_at', 'created_at', 'updated_at', 'two_factor_confirmed_at', 'last_login_at', 'admin_granted_at', 'withdrawal_started_at', 'proposes_since', 'proposes_settings_since'],
        'navigations' => ['created_at', 'updated_at'],
        'notifications' => ['read_at', 'created_at', 'updated_at'],
        'oauth_access_tokens' => ['created_at', 'updated_at', 'expires_at'],
        'oauth_auth_codes' => ['expires_at'],
        'oauth_clients' => ['created_at', 'updated_at', 'used_at'],
        'oauth_device_codes' => ['user_approved_at', 'last_polled_at', 'expires_at'],
        'oauth_refresh_tokens' => ['expires_at'],
        'openpne4_upgrade_state' => ['started_at', 'finished_at', 'created_at', 'updated_at'],
        'passkeys' => ['last_used_at', 'created_at', 'updated_at'],
        'password_codes' => ['created_at', 'expires_at'],
        'external_accounts' => ['created_at', 'last_used_at', 'asked_at', 'stopped_at'],
        'password_help_requests' => ['created_at', 'approved_at', 'usable_at', 'stopped_at', 'used_at', 'hold_ended_at'],
        'password_helpers' => ['accepted_at', 'created_at'],
        'password_pages' => ['created_at'],
        'password_reset_tokens' => ['created_at'],
        'personal_access_tokens' => ['last_used_at', 'expires_at', 'created_at', 'updated_at'],
        'poll_votes' => ['created_at'],
        'polls' => ['closes_at', 'closed_at', 'created_at', 'updated_at'],
        'profile_options' => ['created_at', 'updated_at'],
        'profiles' => ['created_at', 'updated_at'],
        'push_subscriptions' => ['created_at', 'updated_at'],
        'reactions' => ['created_at', 'updated_at'],
        'registration_tokens' => ['created_at'],
        'second_factor_undos' => ['created_at'],
        'site_reactions' => ['created_at', 'updated_at'],
        'stickers' => ['created_at', 'updated_at'],
        'timeline_posts' => ['created_at', 'updated_at', 'link_card_synced_at', 'edited_at'],
        'todo_lists' => ['created_at', 'updated_at'],
        'todos' => ['done_at', 'created_at', 'updated_at'],
    ];

    public static function holds(string $table, string $column): bool
    {
        return in_array($column, self::TABLES[$table] ?? [], true);
    }
}
