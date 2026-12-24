<?php

namespace App\Upgrade;

use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Upgrade\Runner\ClassicThemeSelection;
use App\Upgrade\Runner\RegistrationModeSelection;
use App\Upgrade\Runner\UncopiedSettingsNotice;
use App\Upgrade\Steps\BannerImageUpgrade;
use App\Upgrade\Steps\BannerUpgrade;
use App\Upgrade\Steps\BannerUseImageUpgrade;
use App\Upgrade\Steps\DiaryCommentImageUpgrade;
use App\Upgrade\Steps\DiaryCommentReactionUpgrade;
use App\Upgrade\Steps\DiaryCommentUpgrade;
use App\Upgrade\Steps\DiaryImageUpgrade;
use App\Upgrade\Steps\DiaryReactionUpgrade;
use App\Upgrade\Steps\DiaryUpgrade;
use App\Upgrade\Steps\DirectMessageFileUpgrade;
use App\Upgrade\Steps\DirectMessageMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewOnlyFriendsMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageRecipientUpgrade;
use App\Upgrade\Steps\DirectMessageUpgrade;
use App\Upgrade\Steps\FileUpgrade;
use App\Upgrade\Steps\FriendFeatureUpgrade;
use App\Upgrade\Steps\FriendRequestUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\GadgetConfigUpgrade;
use App\Upgrade\Steps\GadgetUpgrade;
use App\Upgrade\Steps\GroupCategoryUpgrade;
use App\Upgrade\Steps\GroupEventCommentImageUpgrade;
use App\Upgrade\Steps\GroupEventCommentReactionUpgrade;
use App\Upgrade\Steps\GroupEventCommentUpgrade;
use App\Upgrade\Steps\GroupEventImageUpgrade;
use App\Upgrade\Steps\GroupEventMemberUpgrade;
use App\Upgrade\Steps\GroupEventPluginFeatureUpgrade;
use App\Upgrade\Steps\GroupEventUpgrade;
use App\Upgrade\Steps\GroupJoinRequestUpgrade;
use App\Upgrade\Steps\GroupMemberUpgrade;
use App\Upgrade\Steps\GroupMessageImageUpgrade;
use App\Upgrade\Steps\GroupMessageReactionUpgrade;
use App\Upgrade\Steps\GroupMessageUpgrade;
use App\Upgrade\Steps\GroupTopicCommentImageUpgrade;
use App\Upgrade\Steps\GroupTopicCommentReactionUpgrade;
use App\Upgrade\Steps\GroupTopicCommentUpgrade;
use App\Upgrade\Steps\GroupTopicImageUpgrade;
use App\Upgrade\Steps\GroupTopicUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\Steps\MailTemplateTranslationUpgrade;
use App\Upgrade\Steps\MailTemplateUpgrade;
use App\Upgrade\Steps\MemberBlockUpgrade;
use App\Upgrade\Steps\MemberImageUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use App\Upgrade\Steps\MemberPreferenceUpgrade;
use App\Upgrade\Steps\MemberProfileUpgrade;
use App\Upgrade\Steps\MemberUpgrade;
use App\Upgrade\Steps\NavigationTranslationUpgrade;
use App\Upgrade\Steps\NavigationUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\ProfileOptionTranslationUpgrade;
use App\Upgrade\Steps\ProfileOptionUpgrade;
use App\Upgrade\Steps\ProfileTranslationUpgrade;
use App\Upgrade\Steps\ProfileUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use App\Upgrade\Steps\TermOverrideUpgrade;
use App\Upgrade\Steps\TimelinePostImageUpgrade;
use App\Upgrade\Steps\TimelinePostUpgrade;
use App\Upgrade\Steps\TimelineReactionUpgrade;
use App\Upgrade\Steps\TimelineReplyUpgrade;
use App\Upgrade\Steps\UploadFileFeatureUpgrade;
use App\Upgrade\Steps\WithdrawnMemberTermEnUpgrade;
use App\Upgrade\Steps\WithdrawnMemberTermJaUpgrade;
use App\Upgrade\Steps\WithdrawnMemberTermUpgrade;

/** The upgrade steps in run order. Adding a feature = adding its step here. */
final class StepRegistry
{
    /**
     * A memberConfigDispositions() key naming a family rather than a literal config name; its
     * members are the registered NotificationKind × NotificationChannel keys.
     */
    public const MEMBER_CONFIG_NOTIFICATION_FAMILY = 'is_send_*_mail / is_send_*_web';

    /**
     * The notification_mail names the mobile (feature-phone) frontend owns. Unlike the member_config
     * family they cannot be enumerated — the set is whatever the source installed — so the preflight
     * recognises them by this prefix instead of by name.
     */
    public const NOTIFICATION_MAIL_MOBILE_PREFIX = 'mobile_';

    /**
     * The community_config family opMessagePlugin writes per invited member (`community_admin_invited_<member_id>`);
     * recognised by prefix since the suffix is a member id.
     */
    public const COMMUNITY_CONFIG_ADMIN_INVITED_PREFIX = 'community_admin_invited_';

    public const SNS_CONFIG_MOBILE_COLOR_PREFIX = 'mobile_frontend_core_color_';

    public const SNS_CONFIG_RICHTEXTAREA_PREFIX = 'richtextarea_';

    public const SNS_CONFIG_PREFIXES = [self::SNS_CONFIG_MOBILE_COLOR_PREFIX, self::SNS_CONFIG_RICHTEXTAREA_PREFIX];

    /** OpenPNE 3's per-plugin migration bookkeeping, `<plugin>_revision`; a symfony plugin's name ends in `Plugin`. */
    public const SNS_CONFIG_PLUGIN_REVISION_SUFFIX = 'Plugin_revision';

    /** OpenPNE 3's per-plugin install bookkeeping, `<plugin>_needs_data_load`. */
    public const SNS_CONFIG_PLUGIN_DATA_LOAD_SUFFIX = 'Plugin_needs_data_load';

    public const SNS_CONFIG_SUFFIXES = [self::SNS_CONFIG_PLUGIN_REVISION_SUFFIX, self::SNS_CONFIG_PLUGIN_DATA_LOAD_SUFFIX];

    /** The member_config family opMessagePlugin writes per community a member opted out of (`community_message_unsubscribe_<community_id>`). */
    public const MEMBER_CONFIG_COMMUNITY_MESSAGE_UNSUBSCRIBE_PREFIX = 'community_message_unsubscribe_';

    /** @return list<class-string<UpgradeStep>> */
    public static function classes(): array
    {
        return [
            // files have no FK dependency and are referenced by groups.file_id and every owning
            // image/attachment table, so the file step runs before anything that points at a file.
            FileUpgrade::class,
            MemberUpgrade::class,
            // member_preferences references members; only the member step must precede it.
            MemberPreferenceUpgrade::class,
            // Same shape for the notification opt-in keys; only the member step must precede it.
            MemberNotificationSettingUpgrade::class,
            // After it: these take auto-increment ids, which its source ids must not land on later.
            DirectMessageNewMailSettingUpgrade::class,
            DirectMessageNewOnlyFriendsMailSettingUpgrade::class,
            FriendshipUpgrade::class,
            FriendRequestUpgrade::class,
            MemberBlockUpgrade::class,
            DiaryUpgrade::class,
            // diary_comments.diary_id references diaries.id, so comments run after diaries.
            DiaryCommentUpgrade::class,
            // timeline_posts reference members; a reply references its root through the cascading
            // self-FK, so the thread starters run first (ActivityThread decides which rows are which).
            TimelinePostUpgrade::class,
            TimelineReplyUpgrade::class,
            // Profile definitions before member values (FK order: a member_profile row
            // references profiles and profile_options).
            ProfileUpgrade::class,
            ProfileOptionUpgrade::class,
            ProfileTranslationUpgrade::class,
            ProfileOptionTranslationUpgrade::class,
            MemberProfileUpgrade::class,
            // FK order: groups reference group_categories; group_members and
            // group_join_requests reference groups (and members, already migrated).
            GroupCategoryUpgrade::class,
            GroupUpgrade::class,
            GroupMemberUpgrade::class,
            GroupJoinRequestUpgrade::class,
            // group_topics reference groups; their comments reference the topics.
            GroupTopicUpgrade::class,
            GroupTopicCommentUpgrade::class,
            // group_events reference groups; their comments and RSVP pivot reference the events.
            GroupEventUpgrade::class,
            GroupEventCommentUpgrade::class,
            GroupEventMemberUpgrade::class,
            // group_messages reference groups and members; a reply's lineage column carries no FK.
            GroupMessageUpgrade::class,
            // A like lands on what its letter names, every one of which exists by here.
            TimelineReactionUpgrade::class,
            GroupMessageReactionUpgrade::class,
            DiaryReactionUpgrade::class,
            DiaryCommentReactionUpgrade::class,
            GroupTopicCommentReactionUpgrade::class,
            GroupEventCommentReactionUpgrade::class,
            // navigation_translations.id references navigations.id, so translations run after.
            NavigationUpgrade::class,
            NavigationTranslationUpgrade::class,
            // gadget_configs.gadget_id references gadgets.id, so configs run after gadgets.
            GadgetUpgrade::class,
            GadgetConfigUpgrade::class,
            // sns_settings is independent (no FK); migrates the sns_config keys SnsSettingKey opts in.
            SnsSettingUpgrade::class,
            // term_overrides is independent too; the PC sns_term rows, name for name.
            TermOverrideUpgrade::class,
            // term_overrides again: the withdrawn-member nickname of sns_config, one row per locale.
            WithdrawnMemberTermJaUpgrade::class,
            WithdrawnMemberTermEnUpgrade::class,
            // Same target, also FK-free: OpenPNE 3's feature availability (`plugin`, plus sns_config's
            // enable_friend_link), each writing only the units OpenPNE 3 had switched off.
            PluginFeatureUpgrade::class,
            GroupEventPluginFeatureUpgrade::class,
            FriendFeatureUpgrade::class,
            // The same target again, the one step switching a unit on (the upload box is off by default).
            UploadFileFeatureUpgrade::class,
            // mail_templates is independent (no FK); mail_template_translations references it, so the
            // parent runs first.
            MailTemplateUpgrade::class,
            MailTemplateTranslationUpgrade::class,
            // direct_messages reference members; direct_message_recipients reference them, so they run first.
            DirectMessageUpgrade::class,
            DirectMessageRecipientUpgrade::class,
            // Image join rows: each references a file (FileUpgrade, first) plus its owning member or
            // post (all migrated above), so they run last.
            MemberImageUpgrade::class,
            DiaryImageUpgrade::class,
            DiaryCommentImageUpgrade::class,
            GroupTopicImageUpgrade::class,
            GroupTopicCommentImageUpgrade::class,
            GroupEventImageUpgrade::class,
            GroupEventCommentImageUpgrade::class,
            TimelinePostImageUpgrade::class,
            GroupMessageImageUpgrade::class,
            // banner_images reference files; banner_use_images reference banners and banner_images.
            BannerUpgrade::class,
            BannerImageUpgrade::class,
            BannerUseImageUpgrade::class,
            // direct_message_files reference the direct messages (above) and the files (FileUpgrade, first).
            DirectMessageFileUpgrade::class,
        ];
    }

    /** @return list<UpgradeStep> */
    public static function all(): array
    {
        return array_map(static fn (string $class): UpgradeStep => new $class, self::classes());
    }

    /**
     * Every OpenPNE 3 source table no standalone step drives, each with its disposition; together with
     * the steps' FROM tables this covers the whole source DDL.
     *
     * @return array<string, string> source table => reason
     */
    public static function unsteppedSourceTables(): array
    {
        return [
            'file_bin' => 'OpenPNE 3 file bytes. Not a copy step: the runner migrates it by an in-place ALTER that re-points the file_id FK from `file` onto `files` (the file_bin schema is frozen, and FileUpgrade keeps file.id, for exactly that), so the gigabytes of BLOBs are never rewritten.',
            'banner_translation' => 'OpenPNE 3 banner caption (I18n). Not migrated: the caption was an admin-only label, never rendered, and OpenPNE 4 labels the fixed placements in the UI.',
            'community_member_position' => 'OpenPNE 3 community role rows. Not a standalone source→target step: GroupMemberUpgrade flattens admin/sub_admin onto group_members.role and GroupUpgrade reads admin_confirm into groups.pending_admin_member_id (not one an earlier admin made), both via correlated subquery. The sub_admin_confirm / nomination-handshake rows are dropped: OpenPNE 4 has no nomination handshake.',
            'deleted_message' => 'OpenPNE 3 message trash index. Not a standalone source→target step: DirectMessageUpgrade / DirectMessageRecipientUpgrade fold its is_deleted (trash) and per-pointer purge into the direct_messages.sender_* / direct_message_recipients.recipient_* soft-delete columns via correlated subquery.',
            'message_type' => 'OpenPNE 3 message-type registry. Not read: every `message` row is a letter and migrates whatever its type (DirectMessageUpgrade gaps `message_type_id`), and OpenPNE 4 has no message-type concept.',
            'message_type_translation' => 'OpenPNE 3 message-type I18n labels (the default subject/body templates per type). Not migrated: the letters carry their stored subject and body, and OpenPNE 4 has no per-type template.',
            'sns_term' => 'OpenPNE 3 term registry (name, application). Read by TermOverrideUpgrade\'s subqueries for the PC rows of TermOverrideUpgrade::SOURCE_NAMES; the values live in sns_term_translation, the step\'s FROM.',
            'community_config' => 'OpenPNE 3 community KV settings. Read by GroupUpgrade\'s correlated subqueries one name at a time; communityConfigDispositions() is the per-name coverage.',
            // File-owning tables whose rows are not migrated; their binaries still migrate with a null owner.
            'oauth_consumer' => 'OpenPNE 3 OAuth consumer registry (incl. a consumer logo file_id). OpenPNE 4 has no OAuth provider, so the table is not migrated; the logo binary is kept with a null owner.',
            'blacklist' => 'OpenPNE 3 feature-phone UID blacklist. Not migrated: the mobile frontend is out of scope, so no UID exists to block.',
            'o_auth_admin_token' => 'OpenPNE 3 OAuth 1.0 admin access tokens. Not migrated: OpenPNE 4 has no OAuth provider (see oauth_consumer).',
            'o_auth_member_token' => 'OpenPNE 3 OAuth 1.0 member access tokens. Not migrated: OpenPNE 4 has no OAuth provider (see oauth_consumer).',
            'openid_trust_log' => 'OpenPNE 3 OpenID relying-party trust log. Not migrated: OpenID sign-in is out of scope.',
            'session' => 'OpenPNE 3 PHP session store. Not migrated: a session cannot carry across the cutover, so members sign in again.',
            'diary_comment_update' => 'OpenPNE 3 marker of each diary a member commented on and when. Not migrated: OpenPNE 4 derives the comment history from diary_comments (DiaryCommentHistory).',
            'diary_comment_unread' => 'OpenPNE 3 per-diary unread-comment flag for the diary\'s owner. Not migrated: OpenPNE 4 keeps no diary-comment unread state; the diary_commented notification stands in.',
            'skin_config' => 'OpenPNE 3 skin settings. Not migrated: no OpenPNE 3 application code read the table, and OpenPNE 4 keeps a site\'s appearance in its own admin settings.',
            'admin_user' => 'OpenPNE 3 administrator logins (username and password). Not migrated: an OpenPNE 4 administrator is a member holding the role, so the operator invites them again; LoginPreflight counts the rows (W-ADMIN-USER-NOT-COPIED).',
        ];
    }

    /**
     * OpenPNE 3 plugins whose source tables are legitimately absent when the plugin is not installed,
     * each with the minimum plugin version that has all of them. A fully absent group is created
     * empty so its steps no-op; a partially present group aborts as an old or corrupt plugin, naming
     * the floor.
     *
     * @return array<string, array{floor: string, tables: list<string>}>
     */
    public static function optionalPluginSources(): array
    {
        return [
            'opDiaryPlugin' => [
                'floor' => '1.1.1',
                'tables' => ['diary', 'diary_comment', 'diary_image', 'diary_comment_image'],
            ],
            'opMessagePlugin' => [
                'floor' => '0.8.2',
                'tables' => ['message', 'message_file', 'message_send_list', 'deleted_message'],
            ],
            'opLikePlugin' => [
                'floor' => '0.9.0',
                'tables' => ['nice'],
            ],
            'opCommunityTopicPlugin' => [
                'floor' => '1.0.0',
                // The *_image tables arrived in opCommunityTopic 1.0.0, so an older plugin is a partial group.
                'tables' => [
                    'community_topic', 'community_topic_comment', 'community_event', 'community_event_comment',
                    'community_event_member', 'community_topic_image', 'community_topic_comment_image',
                    'community_event_image', 'community_event_comment_image',
                ],
            ],
        ];
    }

    /**
     * file_id columns on a migrated table that FileUpgrade deliberately leaves without an owner, with
     * the reason; the coverage audit treats them as accounted for. Empty is a valid state.
     *
     * @return array<string, string> "table.column" => reason
     */
    public static function unownedFileColumns(): array
    {
        return [];
    }

    /**
     * Disposition of each known OpenPNE 3 `member_config` name: a name is a row, not a column, so
     * this is the per-name coverage the per-step column audit cannot give. A name absent here is an
     * unrecognised custom config the upgrade does not migrate.
     *
     * @return array<string, string> member_config name => where it goes / why it is dropped
     */
    public static function memberConfigDispositions(): array
    {
        return [
            // Migrated to typed members columns / the preference store.
            'pc_address' => 'members.email (PC address preferred), MemberUpgrade.',
            'mobile_address' => 'members.email fallback when no PC address, MemberUpgrade.',
            'password' => 'members.password (wrapped as bcrypt(md5) by PasswordWrap, plain bcrypt after first login), MemberUpgrade.',
            'profile_page_public_flag' => 'members.profile_visibility, MemberUpgrade.',
            'language' => 'members.locale (ja_JP→ja, …), MemberUpgrade.',
            'lastLogin' => 'members.last_login_at (value_datetime, OpenPNE 3\'s last-access time), MemberUpgrade.',
            'diary_public_flag' => 'member_preferences[diary_default_visibility], MemberPreferenceUpgrade.',
            'age_public_flag' => 'member_preferences[age_visibility], MemberPreferenceUpgrade.',
            // Owned by another OpenPNE 4 surface, migrated with that feature (not here).
            'is_send_*_mail / is_send_*_web' => 'member_notification_settings (kind × channel rows), MemberNotificationSettingUpgrade (the direct-message mail keys: DirectMessageMailSettingUpgrade). Only the registered NotificationKind keys migrate; an is_send_ name outside the registry is an unrecognised custom key the upgrade does not carry.',
            DirectMessageMailSettingUpgrade::TEMPLATE_GATE => 'member_notification_settings: \'0\' turns the mail of direct_message_new and direct_message_new_only_friends off, as OpenPNE 3 sent no new-message mail then, DirectMessageMailSettingUpgrade.',
            // Intentionally dropped: no OpenPNE 4 consumer.
            'op_screen_name' => 'Dropped: OpenPNE 4 has no screen-name handle; members are shown by their nickname.',
            'time_zone' => 'Dropped: no per-member timezone rendering in OpenPNE 4.',
            'daily_news' => 'Dropped: daily-news digest is not in scope.',
            'secret_question' => 'Dropped: secret-question recovery is not in scope.',
            'secret_answer' => 'Dropped: secret-question recovery is not in scope.',
            'mobile_uid' => 'Dropped: mobile (feature-phone) frontend is not in scope.',
            'mobile_cookie_uid' => 'Dropped: mobile (feature-phone) frontend is not in scope.',
            'api_key' => 'Dropped: API authentication is handled by the framework, not member_config.',
            'mail_address_hash' => 'Dropped: derived lookup hash, recomputable when needed.',
            'is_admin_invited' => 'Dropped: registration-flow flag with no OpenPNE 4 successor.',
            'remember_key' => 'Dropped: a member login is kept by its session, not a remember-me token.',
            'register_token' => 'Dropped: registration/confirmation-flow token, transient.',
            'register_auth_mode' => 'Dropped: registration-flow state, transient.',
            'pc_address_pre' => 'Dropped: pending email-change confirmation, handled by Laravel verification.',
            'pc_address_token' => 'Dropped: pending email-change confirmation token.',
            'mobile_address_pre' => 'Dropped: mobile frontend not in scope.',
            'mobile_address_token' => 'Dropped: mobile frontend not in scope.',
            'notification_center' => 'Dropped: OpenPNE 3 stored each member\'s notification-center items as one serialized value; OpenPNE 4 notifications are written by OpenPNE 4 events, so the list starts empty.',
            'password_recovery_token' => 'Dropped: opAuthMailAddressPlugin\'s pending password-recovery token, transient; OpenPNE 4 issues its own reset links.',
            'is_send_pc_birthday_mail' => 'Dropped: OpenPNE 3\'s mail-settings form wrote it for the friends\' birthday mail, which OpenPNE 4 does not send.',
            'is_send_mobile_birthday_mail' => 'Dropped: the mobile address\'s switch for the friends\' birthday mail, which OpenPNE 4 does not send.',
            MemberNotificationSettingUpgrade::MOBILE_FRIEND_LINK_COMPLETE => 'member_notification_settings[friend_link_complete, mail] for a member with no PC address, whose mobile address becomes the email; else dropped, as it governed only the mobile address. MemberNotificationSettingUpgrade.',
            'is_send_pc_friendLinkRequest_mail' => 'Dropped: OpenPNE 3\'s mail-settings form wrote it for the friendLinkRequest template, but the friend-request mail read `is_send_pc_friendLinkConfirm_mail` (migrated as friend_link_confirm), so it never took effect.',
            self::MEMBER_CONFIG_COMMUNITY_MESSAGE_UNSUBSCRIBE_PREFIX.'*' => 'Dropped: opMessagePlugin\'s per-community opt-out from community messages; only past letters are carried, so there is nothing left to opt out of.',
        ];
    }

    /**
     * Every literal `member_config` name the upgrade recognises, for the preflight's unknown-name
     * scan. Unioned from memberConfigDispositions() and the registries the steps build their filters
     * from, so registering a key keeps it recognised even when the disposition map lags.
     *
     * @return list<string>
     */
    public static function knownMemberConfigNames(): array
    {
        $names = array_values(array_filter(
            array_keys(self::memberConfigDispositions()),
            static fn (string $name): bool => $name !== self::MEMBER_CONFIG_NOTIFICATION_FAMILY
                && $name !== self::MEMBER_CONFIG_COMMUNITY_MESSAGE_UNSUBSCRIBE_PREFIX.'*',
        ));

        foreach (PreferenceKey::upgradableCases() as $key) {
            $names[] = $key->op3SourceName();
        }

        foreach (NotificationKind::importableCases() as $kind) {
            foreach (NotificationChannel::cases() as $channel) {
                $names[] = $kind->op3ConfigName($channel);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Every literal `community_config` name the upgrade recognises, for the preflight's unknown-name
     * scan. GroupUpgrade reads them all by subquery, so the disposition map is the only list; the
     * admin-invited family is excluded here and matched by COMMUNITY_CONFIG_ADMIN_INVITED_PREFIX.
     *
     * @return list<string>
     */
    public static function knownCommunityConfigNames(): array
    {
        return array_values(array_filter(
            array_keys(self::communityConfigDispositions()),
            static fn (string $name): bool => $name !== self::COMMUNITY_CONFIG_ADMIN_INVITED_PREFIX.'*',
        ));
    }

    /**
     * Disposition of each known OpenPNE 3 `community_config` name, the per-name coverage for a table
     * read only by subquery (GroupUpgrade). A name absent here is an unrecognised custom config the
     * upgrade does not migrate.
     *
     * @return array<string, string> community_config name => where it goes / why it is dropped
     */
    public static function communityConfigDispositions(): array
    {
        return [
            // Flattened onto typed groups columns.
            'register_policy' => 'groups.register_policy (open→Open, close→Approval; missing→Open), GroupUpgrade.',
            'register_poricy' => 'groups.register_policy where the community has no register_policy: the name a conversion from OpenPNE 2 wrote it under.',
            'description' => 'groups.description, GroupUpgrade.',
            'public_flag' => 'groups.topic_read_access (public→Everyone, auth_commu_member→MembersOnly; missing→Everyone), GroupUpgrade. Shared read gate for both the topic board and events (OpenPNE 3 reads the same config for both).',
            'topic_authority' => 'groups.topic_post_authority (public→Members, admin_only→AdminsOnly; missing→Members), GroupUpgrade. Shared post gate for both the topic board and events.',
            'is_default' => 'groups.is_default (KV "1"→true, else false), GroupUpgrade.',
            'is_send_pc_joinCommunity_mail' => 'groups.is_join_notification_enabled (KV "0"→false, missing/else→true), GroupUpgrade.',
            // Dropped: the mobile (feature-phone) frontend is out of scope.
            'is_send_mobile_joinCommunity_mail' => 'Dropped: mobile join-notification opt-in — the mobile frontend is out of scope.',
            'send_message_permission' => 'Dropped: opMessagePlugin\'s rule for who may message every member of a community (admin / sub-admin / any member); OpenPNE 4 has no send-to-all-members action for it to gate.',
            self::COMMUNITY_CONFIG_ADMIN_INVITED_PREFIX.'*' => 'Dropped: opMessagePlugin\'s pass letting an admin-invited member join an approval-required community without approval, deleted on join; a member invited but not yet joined needs approval again.',
        ];
    }

    /**
     * Disposition of each OpenPNE 3 `notification_mail` name: the step's `name IN (…)` filter carries
     * only the templates OpenPNE 4 sends, so this is the per-name coverage for the rest. The migrated
     * entries must track MailTemplate::importable().
     *
     * @return array<string, string> notification_mail name => where it goes / why it is dropped
     */
    public static function notificationMailDispositions(): array
    {
        return [
            // Migrated to mail_templates (+ mail_template_translations for the per-locale wording).
            'pc_requestRegisterURL' => 'mail_templates[registration-link]. Required mail: is_enabled forced on.',
            'pc_changeMailAddress' => 'mail_templates[email-change-confirm]. Required mail: is_enabled forced on.',
            'pc_friendLinkComplete' => 'mail_templates[friend-accepted]. Configurable: is_enabled carried over.',
            'pc_friendLinkRequest' => 'mail_templates[friend-requested]. Configurable: is_enabled carried over.',
            'pc_notifyNewMessage' => 'mail_templates[direct-message-received]. Configurable: is_enabled carried over.',
            'pc_notifyNewDiaryComment' => 'mail_templates[diary-comment]. Not admin-toggleable (member opt-out lives in member_notification_settings): is_enabled forced on.',
            'pc_notifyNewDiary' => 'mail_templates[diary-posted]. Not admin-toggleable (member opt-out lives in member_notification_settings): is_enabled forced on.',
            'pc_notifyCommunityPosting' => 'mail_templates[group-posting]. Configurable: is_enabled carried over. One template for topic and event comments and the new-post broadcasts.',
            'pc_timelineNewPost' => 'mail_templates[timeline-posting]. Configurable: is_enabled carried over. One template for the new-post broadcast and the reply notifications.',
            'pc_registerEnd' => 'mail_templates[registration-complete]. Not admin-toggleable (transactional): is_enabled forced on.',
            'pc_leave' => 'mail_templates[withdrawal-complete]. Not admin-toggleable (transactional): is_enabled forced on.',
            'pc_joinCommunity' => 'mail_templates[group-join]. Configurable: is_enabled carried over. The per-community opt-in lands on groups.is_join_notification_enabled (GroupUpgrade).',
            'pc_signature' => 'mail_templates[signature]. Appended to every sendable body; not itself toggleable.',
            // Dropped: deliberately not carried.
            'pc_reissuedPassword' => 'Dropped: OpenPNE 3 mailed a new plaintext password; OpenPNE 4 sends a reset link (password-reset) instead — a different mail with no OpenPNE 3 wording to carry.',
            'pc_birthday' => 'Dropped: OpenPNE 4 has no birthday digest (its template needs loop/filter constructs the sandboxed renderer does not support).',
            'pc_dailyNews' => 'Dropped: the daily-news digest is not in scope.',
            // Dropped: the feature-phone frontend is out of scope; every mobile_ row is excluded by the name filter.
            self::NOTIFICATION_MAIL_MOBILE_PREFIX.'*' => 'Dropped: the mobile (feature-phone) frontend is not in scope.',
        ];
    }

    /**
     * Every literal `notification_mail` name the upgrade recognises, for the preflight's unknown-name scan.
     * The mobile family is excluded here and matched by NOTIFICATION_MAIL_MOBILE_PREFIX instead, so a name
     * outside both is a third-party plugin's template the upgrade has no home for.
     *
     * @return list<string>
     */
    public static function knownNotificationMailNames(): array
    {
        return array_values(array_filter(
            array_keys(self::notificationMailDispositions()),
            static fn (string $name): bool => $name !== self::NOTIFICATION_MAIL_MOBILE_PREFIX.'*',
        ));
    }

    /**
     * Disposition of each OpenPNE 3 `sns_config` name the upgrade knows, copied or not; a name read
     * by a step or pass of its own is listed by that reader's constant.
     *
     * @return array<string, string> sns_config name (a family as `prefix*` / `*suffix`) => where it goes / why it is dropped
     */
    public static function snsConfigDispositions(): array
    {
        $dispositions = [];
        $underPlugin = (new SnsSettingUpgrade)->unreadUnderPlugin();
        foreach (SnsSettingKey::cases() as $key) {
            if ($key->isMigratedFromOp3()) {
                $dispositions[(string) $key->op3SourceName()] = isset($underPlugin[$key->value])
                    ? "sns_settings[{$key->value}] (left out where the plugin table shows {$underPlugin[$key->value]} enabled), SnsSettingUpgrade."
                    : "sns_settings[{$key->value}], SnsSettingUpgrade.";
            }
        }

        $feature = SnsSettingKey::FeatureFriendEnabled->value;
        $registration = SnsSettingKey::RegistrationMode->value;
        $phone = 'Dropped: the mobile (feature-phone) frontend is not in scope.';

        return $dispositions + [
            // Not copied by SnsSettingUpgrade.
            FriendFeatureUpgrade::SOURCE_NAME => "sns_settings[{$feature}] (written only when OpenPNE 3 had it off), FriendFeatureUpgrade.",
            WithdrawnMemberTermUpgrade::SOURCE_NAME => 'term_overrides['.WithdrawnMemberTermUpgrade::TERM.'] (ja and en), WithdrawnMemberTermJaUpgrade / WithdrawnMemberTermEnUpgrade.',
            ClassicThemeSelection::SOURCE_NAME => 'sns_settings['.SnsSettingKey::ClassicTheme->value.'] with the skin plugins in `plugin`, ClassicThemeSelection.',
            RegistrationModeSelection::ENABLE_REGISTRATION => "sns_settings[{$registration}], RegistrationModeSelection.",
            RegistrationModeSelection::INVITE_MODE => "sns_settings[{$registration}], RegistrationModeSelection.",
            RegistrationModeSelection::MAIL_ENABLE_PC => "sns_settings[{$registration}], RegistrationModeSelection.",
            UncopiedSettingsNotice::IMAGE_MAX_FILESIZE => 'Not copied: the per-file limit is the OPENPNE_IMAGE_MAX_UPLOAD_KB environment variable; the run prints the value to set (UncopiedSettingsNotice).',
            'is_use_captcha' => 'Not copied: CAPTCHA starts on, whatever OpenPNE 3 had.',
            // Dropped: no OpenPNE 4 counterpart.
            'enable_pc' => 'Dropped: there is no PC / mobile split.',
            'enable_mobile' => 'Dropped: there is no PC / mobile split.',
            'op_auth_MailAddress_plugin_enable_mobile' => $phone,
            'is_check_mobile_ip' => $phone,
            'retrieve_uid' => $phone,
            'font_size' => $phone,
            'mobile_image_max_size' => $phone,
            'mobile_html_head' => $phone,
            'mobile_header' => $phone,
            'mobile_footer' => $phone,
            'op_diary_plugin_use_email_post' => $phone,
            self::SNS_CONFIG_MOBILE_COLOR_PREFIX.'*' => $phone,
            'enable_openid' => 'Dropped: OpenID sign-in is not in scope.',
            // opAuthOpenIDPlugin's admin form (opAuthAdapter::setAuthConfig) stores these two.
            'op_auth_OpenID_plugin_invite_mode' => 'Dropped: OpenID sign-in is not in scope.',
            'op_auth_OpenID_plugin_enable_pc' => 'Dropped: OpenID sign-in is not in scope.',
            // OpenPNE 3's migration bookkeeping for the core; a plugin's is the suffix family below.
            'OpenPNE_revision' => 'Dropped: OpenPNE 3\'s migration bookkeeping.',
            'enable_connection' => 'Dropped: the external-connection (OAuth provider) options are not in scope.',
            'enable_jsonapi' => 'Dropped: the JSON API is not in scope.',
            'op_diary_plugin_diary_api_limit' => 'Dropped: the JSON API is not in scope.',
            'op_diary_plugin_diary_comment_api_limit' => 'Dropped: the JSON API is not in scope.',
            'google_maps_api_key' => 'Dropped: no Google Maps embedding.',
            // Left by an OpenPNE 3 before 3.8.27, which still had the field on the API keys page.
            'google_AJAX_search_api_key' => 'Dropped: no Google search embedding.',
            'daily_news_day' => 'Dropped: the daily-news digest is not in scope.',
            self::SNS_CONFIG_RICHTEXTAREA_PREFIX.'*' => 'Dropped: the OpenPNE 3 rich-text editor is not carried.',
            'op_timeline_plugin_view_photo' => 'Dropped: timeline photos always show.',
            'op_timeline_plugin_timeline_comment_reply' => 'Dropped: a reply names someone with an @mention instead.',
            'pc_home_information' => 'Dropped: OpenPNE 3 drew the information box from the gadget\'s own config, which GadgetConfigUpgrade carries.',
            'external_pc_login_url' => 'Dropped: signing out or a failed sign-in stays on this site\'s login page.',
            'external_mobile_login_url' => 'Dropped: signing out or a failed sign-in stays on this site\'s login page.',
            'ignored_sns_config' => 'Dropped: no site setting hides a member settings section.',
            'enable_language' => 'Dropped: every member can pick the language.',
            '*'.self::SNS_CONFIG_PLUGIN_REVISION_SUFFIX => 'Dropped: OpenPNE 3\'s per-plugin migration bookkeeping.',
            '*'.self::SNS_CONFIG_PLUGIN_DATA_LOAD_SUFFIX => 'Dropped: OpenPNE 3\'s per-plugin install bookkeeping.',
        ];
    }

    /**
     * Every literal `sns_config` name the upgrade recognises, for the preflight's unknown-name scan; the
     * families are matched by SNS_CONFIG_PREFIXES and SNS_CONFIG_SUFFIXES instead.
     *
     * @return list<string>
     */
    public static function knownSnsConfigNames(): array
    {
        return array_values(array_filter(
            array_keys(self::snsConfigDispositions()),
            static fn (string $name): bool => ! str_contains($name, '*'),
        ));
    }
}
