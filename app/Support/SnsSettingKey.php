<?php

declare(strict_types=1);

namespace App\Support;

use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Features\Stickers\StickerLook;
use App\Features\Stickers\WordSticker;

/**
 * The closed registry of site-wide settings in `sns_settings`; the stored row is the single source of
 * truth and {@see default} answers only while no row exists.
 */
enum SnsSettingKey: string
{
    case SnsName = 'sns_name';

    case SnsTitle = 'sns_title';

    case AdminMailAddress = 'admin_mail_address';

    case SurfaceMode = 'surface_mode';

    /** Stores an App\Features\Auth\RegistrationMode value. */
    case RegistrationMode = 'registration_mode';

    case CaptchaEnabled = 'captcha_enabled';
    case RegisterWithoutEmail = 'register_without_email';

    case AllowWebPublicAge = 'allow_web_public_age';
    case AdministratorsEditMembers = 'administrators_edit_members';

    /** An App\Features\Profile\ProfileVisibilityPolicy value. */
    case ProfileVisibilityPolicy = 'profile_visibility_policy';

    /** Off refuses new posts and replies; what is already posted stays readable. */
    case TimelinePostingEnabled = 'timeline_posting_enabled';

    /**
     * The mail default of the "new post" kinds, which a member's own row overrides. An absent row means
     * on, as in OpenPNE 3, but openpne:install writes a new site's off (docs/internals/notifications.md,
     * "The per-member catalog").
     */
    case TimelineNewPostMailDefault = 'timeline_new_post_mail_default';

    case DiaryNewPostMailDefault = 'diary_new_post_mail_default';

    /** A new %diary% is announced on the %activity% as its author (OpenPNE 3 op_diary_plugin_update_activity). */
    case DiaryAutoTimelinePost = 'diary_auto_timeline_post';

    /** A new %topic% or event is announced on the %activity% as its author (OpenPNE 3 op_community_topic_plugin_update_activity). */
    case GroupAutoTimelinePost = 'group_auto_timeline_post';

    /** Off also closes the guest-reachable diary screens, as OpenPNE 3 did. */
    case DiaryAllowWebPublic = 'diary_allow_web_public';

    /** The site-wide search screen only; a member archive's keyword filter is not this. */
    case DiarySearchEnabled = 'diary_search_enabled';

    case DiarySearchPeriodEnabled = 'diary_search_period_enabled';

    /** Days back from today's midnight that the site-wide search covers while the period switch is on; 0 is today alone, as OpenPNE 3 read it. */
    case DiarySearchPeriodDays = 'diary_search_period_days';

    /** An App\Gadgets\GadgetLayout id (layoutA/B/C). */
    case GadgetHomeLayout = 'gadget_home_layout';

    case GadgetProfileLayout = 'gadget_profile_layout';

    case GadgetLoginLayout = 'gadget_login_layout';

    case CustomCss = 'customizing_css';

    /** Operator HTML, emitted raw in the Classic shell. */
    case PcHtmlHead = 'pc_html_head';

    case PcHtmlTop2 = 'pc_html_top2';

    case PcHtmlTop = 'pc_html_top';

    case PcHtmlBottom2 = 'pc_html_bottom2';

    case PcHtmlBottom = 'pc_html_bottom';

    /** Operator HTML, emitted raw; chosen by page security (OpenPNE 3 isSecurePage), not the viewer's login state. */
    case FooterBefore = 'footer_before';

    case FooterAfter = 'footer_after';

    case InsertTop2Markdown = 'insert_top2_markdown';

    case InsertTopMarkdown = 'insert_top_markdown';

    case InsertBottom2Markdown = 'insert_bottom2_markdown';

    case InsertBottomMarkdown = 'insert_bottom_markdown';

    case FooterBeforeMarkdown = 'footer_before_markdown';

    case FooterAfterMarkdown = 'footer_after_markdown';

    /** Operator HTML for the Modern shell, printed only in raw mode (App\Support\OperatorContent::modernHead() / modernBodyEnd()). */
    case ModernHtmlHead = 'modern_html_head';

    case ModernHtmlBodyEnd = 'modern_html_body_end';

    /** The theme package under public/opSkinThemePlugin the Classic shell wears; '' is the default skin. */
    case ClassicTheme = 'classic_theme';

    /** How many members (not AI accounts) the site may hold; null is no cap (docs/internals/capacity.md, "Member capacity"). */
    case MemberCapacity = 'member_capacity';

    /** How many AI accounts the whole site may hold; null is no cap (docs/internals/capacity.md, "AI account capacity"). */
    case AiAccountCapacity = 'ai_account_capacity';

    /** An absent row means enabled (OpenPNE 3's lazy `plugin` rows). */
    case FeatureDiaryEnabled = 'feature_diary_enabled';

    case FeatureDirectMessageEnabled = 'feature_direct_message_enabled';

    case FeatureTimelineEnabled = 'feature_timeline_enabled';

    case FeatureGroupEnabled = 'feature_group_enabled';

    case FeatureGroupTopicEnabled = 'feature_group_topic_enabled';

    case FeatureGroupEventEnabled = 'feature_group_event_enabled';

    case FeatureGroupTalkEnabled = 'feature_group_talk_enabled';

    case FeatureGroupCalendarEnabled = 'feature_group_calendar_enabled';

    case FeatureGroupTodoEnabled = 'feature_group_todo_enabled';

    /** Upgrades from sns_config `enable_friend_link` through its own step, which writes only a disabled row. */
    case FeatureFriendEnabled = 'feature_friend_enabled';

    /**
     * A kill switch, not the boundary: the bearer token and its abilities keep callers out, so this is
     * fail-open like every other unit (docs/internals/mcp.md, "The flag is a kill switch").
     */
    case FeatureMcpEnabled = 'feature_mcp_enabled';

    /** Upgrades from opLikePlugin's `plugin.is_enabled` through App\Upgrade\Steps\PluginFeatureUpgrade. */
    case FeatureReactionsEnabled = 'feature_reactions_enabled';

    /** An absent row means enabled, but openpne:install writes a new site's off (docs/internals/feature-toggles.md, "Storage"). */
    case FeatureBlockEnabled = 'feature_block_enabled';

    /** Off by default, the one unit that is (docs/internals/feature-toggles.md, "Storage"). */
    case FeatureUploadFileEnabled = 'feature_upload_file_enabled';

    case FeatureStickersEnabled = 'feature_stickers_enabled';

    case FeaturePollsEnabled = 'feature_polls_enabled';

    /** The words offered for a sticker, one a line. */
    case StickerWords = 'sticker_words';

    /** The StickerLook values offered, comma-separated. */
    case StickerLooks = 'sticker_looks';

    /**
     * Off by default: it makes the server request URLs written in bodies, private bodies as well as
     * open ones (docs/internals/link-cards.md, "The setting").
     */
    case LinkCardEnabled = 'link_card_enabled';

    /** On by default: the server sends YouTube nothing for it (docs/internals/link-cards.md, "YouTube videos"). */
    case YoutubeEmbedEnabled = 'youtube_embed_enabled';

    /**
     * A creation gate only, off by default: managing, deleting and revoking tokens for an existing AI
     * account stay available with this off, so switching it off strands nothing.
     */
    case AiAccountsEnabled = 'ai_accounts_enabled';

    case AiAccountLimit = 'ai_account_limit';

    case BrandColor = 'brand_color';

    /** Logo and favicon are `files.name` tokens, not paths. */
    case BrandLogoFile = 'brand_logo_file';

    /** A dark logo stands in for its counterpart in dark mode and is never read without it. */
    case BrandLogoDarkFile = 'brand_logo_dark_file';

    /** Takes the place of the square logo and the site name where the two stand together. */
    case BrandLogoWideFile = 'brand_logo_wide_file';

    case BrandLogoWideDarkFile = 'brand_logo_wide_dark_file';

    /** The Classic header's logo, kept apart from the Modern one on purpose: one image rarely suits both surfaces' backgrounds. */
    case ClassicLogoFile = 'classic_logo_file';

    case BrandFaviconFile = 'brand_favicon_file';

    case BrandFaviconFallback = 'brand_favicon_fallback';

    /** The text on the Modern login screen, Markdown or HTML as its formatKey() says (App\Support\OperatorText). */
    case LoginMessage = 'login_message';

    case LoginMessageFormat = 'login_message_format';

    /** As LoginMessage; the upgrade rewrites OpenPNE 3's raw HTML into Markdown. */
    case UserAgreement = 'user_agreement';

    case UserAgreementFormat = 'user_agreement_format';

    case PrivacyPolicy = 'privacy_policy';

    case PrivacyPolicyFormat = 'privacy_policy_format';

    /** The page Modern serves at `/` (App\Support\ModernHome). */
    case ModernHome = 'modern_home';

    /** What a row of the joined list opens under Modern (App\Support\ModernGroupList). */
    case ModernGroupList = 'modern_group_list';

    /** The text on top of the Modern home, as LoginMessage. */
    case HomeNotice = 'home_notice';

    case HomeNoticeFormat = 'home_notice_format';

    /** The order of the Modern home's blocks, and those left out (App\Features\Home\HomeBlocks). */
    case HomeBlocks = 'home_blocks';

    /** The menu and the bottom tabs of the Modern screens (App\Support\ModernMenu). */
    case ModernMenu = 'modern_menu';

    /** The colors, corners and text size an AI wrote for the Modern screens (App\Support\SiteLook). */
    case SiteLook = 'site_look';

    /**
     * A GroupTalkNotifyMode value: the web default of the `group_talk_new_message` kind, which a
     * member's own row overrides.
     */
    case GroupTalkNotifyDefault = 'group_talk_notify_default';

    case GroupTopicCommentReply = 'group_topic_comment_reply';

    case GroupEventCommentReply = 'group_event_comment_reply';

    /**
     * On by default: a picture over the browser-side thresholds is re-encoded before it is sent, and
     * off, the original goes up for the upload cap to answer, save a Modern area pick (docs/internals/images.md, "Shrinking in the browser").
     */
    case ImageUploadBrowserShrink = 'image_upload_browser_shrink';

    /** OpenPNE 3's footer seed. */
    private const FOOTER_DEFAULT = 'Powered by <a href="https://www.openpne.jp/" target="_blank" rel="noopener">OpenPNE</a>';

    private const FOOTER_MARKDOWN_DEFAULT = 'Powered by [OpenPNE](https://www.openpne.jp/)';

    /** A century, longer than any archive; a bound also keeps `subDays()` away from the int-scale values that wrap into the future. */
    public const DIARY_SEARCH_PERIOD_MAX_DAYS = 36500;

    public function group(): SettingGroup
    {
        return match ($this) {
            self::SnsName, self::SnsTitle, self::AdminMailAddress => SettingGroup::Base,
            self::SurfaceMode => SettingGroup::Surface,
            self::RegistrationMode, self::CaptchaEnabled, self::RegisterWithoutEmail => SettingGroup::Auth,
            self::AllowWebPublicAge, self::ProfileVisibilityPolicy, self::AdministratorsEditMembers => SettingGroup::Privacy,
            self::TimelinePostingEnabled, self::TimelineNewPostMailDefault,
            self::DiaryAutoTimelinePost, self::GroupAutoTimelinePost => SettingGroup::Timeline,
            self::DiaryAllowWebPublic, self::DiarySearchEnabled, self::DiarySearchPeriodEnabled,
            self::DiarySearchPeriodDays, self::DiaryNewPostMailDefault => SettingGroup::Diary,
            self::GadgetHomeLayout, self::GadgetProfileLayout, self::GadgetLoginLayout => SettingGroup::GadgetLayout,
            self::CustomCss, self::PcHtmlHead, self::PcHtmlTop2, self::PcHtmlTop, self::PcHtmlBottom2,
            self::PcHtmlBottom, self::FooterBefore, self::FooterAfter,
            self::InsertTop2Markdown, self::InsertTopMarkdown, self::InsertBottom2Markdown, self::InsertBottomMarkdown,
            self::FooterBeforeMarkdown, self::FooterAfterMarkdown => SettingGroup::Design,
            self::ModernHtmlHead, self::ModernHtmlBodyEnd => SettingGroup::ModernInsert,
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled,
            self::FeatureMcpEnabled, self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled, self::FeatureUploadFileEnabled => SettingGroup::Features,
            self::StickerWords, self::StickerLooks => SettingGroup::Stickers,
            self::LinkCardEnabled, self::YoutubeEmbedEnabled => SettingGroup::LinkCard,
            self::AiAccountsEnabled, self::AiAccountLimit => SettingGroup::Ai,
            self::BrandColor, self::BrandLogoFile, self::BrandLogoDarkFile, self::BrandLogoWideFile, self::BrandLogoWideDarkFile,
            self::ClassicLogoFile, self::BrandFaviconFile, self::BrandFaviconFallback => SettingGroup::Branding,
            self::LoginMessage, self::LoginMessageFormat => SettingGroup::LoginScreen,
            self::UserAgreement, self::UserAgreementFormat, self::PrivacyPolicy, self::PrivacyPolicyFormat => SettingGroup::SitePolicy,
            self::ModernHome, self::HomeNotice, self::HomeNoticeFormat, self::HomeBlocks, self::ModernMenu, self::SiteLook => SettingGroup::LandingPage,
            self::GroupTalkNotifyDefault, self::ModernGroupList => SettingGroup::GroupTalk,
            self::GroupTopicCommentReply, self::GroupEventCommentReply => SettingGroup::GroupBoard,
            self::ImageUploadBrowserShrink => SettingGroup::Images,
            self::ClassicTheme => SettingGroup::Theme,
            self::MemberCapacity, self::AiAccountCapacity => SettingGroup::Capacity,
        };
    }

    /**
     * The OpenPNE 3 `sns_config.name` this setting upgrades from, or null when there is no single
     * source column; RegistrationMode is decided by App\Upgrade\Runner\RegistrationModeSelection.
     */
    public function op3SourceName(): ?string
    {
        return match ($this) {
            self::SnsName => 'sns_name',
            self::SnsTitle => 'sns_title',
            self::AdminMailAddress => 'admin_mail_address',
            // The upgrade establishes classic_default out of band, not as a copied sns_config value.
            self::SurfaceMode => null,
            // OpenPNE 3's enable_cmd is not an ancestor of this: it embedded three named services in the
            // reader's browser, where this fetches arbitrary hosts from the server.
            self::LinkCardEnabled => null,
            // Its YouTube arm is the part kept; the map and Nico Nico Douga arms are not drawn.
            self::YoutubeEmbedEnabled => 'enable_cmd',
            self::ImageUploadBrowserShrink => null,
            // Theme_used alone does not say which skin OpenPNE 3 showed: the active skin plugin decided.
            self::ClassicTheme => null,
            // Written by the host after an upgrade, never copied from a plugin's sns_config row.
            self::MemberCapacity, self::AiAccountCapacity => null,
            self::RegistrationMode, self::RegisterWithoutEmail => null,
            self::CaptchaEnabled => 'is_use_captcha',
            self::AllowWebPublicAge => 'is_allow_web_public_flag_age',
            self::ProfileVisibilityPolicy => 'is_allow_config_public_flag_profile_page',
            // OpenPNE 3 kept each member's choice and no site-wide one.
            self::TimelineNewPostMailDefault, self::DiaryNewPostMailDefault => null,
            self::TimelinePostingEnabled => 'is_allow_post_activity',
            self::DiaryAutoTimelinePost => 'op_diary_plugin_update_activity',
            self::GroupAutoTimelinePost => 'op_community_topic_plugin_update_activity',
            self::DiaryAllowWebPublic => 'op_diary_plugin_use_open_diary',
            self::DiarySearchEnabled => 'op_diary_plugin_search_enable',
            self::DiarySearchPeriodEnabled => 'op_diary_plugin_search_period_enable',
            self::DiarySearchPeriodDays => 'op_diary_plugin_search_period',
            // OpenPNE 3 stored the gadget layout as `{type}_layout` in sns_config (the home context
            // is keyed "home", not "gadget").
            self::GadgetHomeLayout => 'home_layout',
            self::GadgetProfileLayout => 'profile_layout',
            self::GadgetLoginLayout => 'login_layout',
            // Design keys keep the OpenPNE 3 sns_config name verbatim (1:1 copy).
            self::CustomCss, self::PcHtmlHead, self::PcHtmlTop2, self::PcHtmlTop, self::PcHtmlBottom2,
            self::PcHtmlBottom, self::FooterBefore, self::FooterAfter => $this->value,
            // Not a copied value: written from the operator HTML above by App\Support\OperatorContentConversion.
            self::InsertTop2Markdown, self::InsertTopMarkdown, self::InsertBottom2Markdown, self::InsertBottomMarkdown,
            self::FooterBeforeMarkdown, self::FooterAfterMarkdown => null,
            self::ModernHtmlHead, self::ModernHtmlBodyEnd => null,
            // Not a copied value: the feature flags upgrade through App\Upgrade\Steps\FeatureFlagUpgrade
            // steps, which write a row only for a unit OpenPNE 3 had switched off (see above).
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled,
            self::FeatureMcpEnabled, self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled, self::FeatureUploadFileEnabled => null,
            self::StickerWords, self::StickerLooks => null,
            self::AiAccountsEnabled, self::AiAccountLimit, self::AdministratorsEditMembers => null,
            self::BrandColor, self::BrandLogoFile, self::BrandLogoDarkFile, self::BrandLogoWideFile, self::BrandLogoWideDarkFile,
            self::ClassicLogoFile, self::BrandFaviconFile => null,
            // Not a copied value: the upgrade stamps `none` for a migrated site (App\Upgrade\Runner\UpgradeRunner).
            self::BrandFaviconFallback => null,
            // No OpenPNE 3 counterpart: OpenPNE 3 put this kind of copy on the login page through the login
            // gadgets (freeArea), which upgrade as gadgets — there is no sns_config column behind it.
            self::LoginMessage, self::LoginMessageFormat, self::UserAgreementFormat, self::PrivacyPolicyFormat => null,
            // The policy bodies keep the OpenPNE 3 sns_config name verbatim; only their markup is
            // rewritten, by the post-walk pass (the walk copies the value as-is).
            self::UserAgreement, self::PrivacyPolicy => $this->value,
            self::ModernHome, self::ModernGroupList => null,
            // Filled once by the upgrade from the OpenPNE 3 home's gadgets (HomeNoticeStamp), not from sns_config.
            self::HomeNotice, self::HomeNoticeFormat, self::HomeBlocks, self::ModernMenu, self::SiteLook => null,
            self::GroupTalkNotifyDefault => null,
            self::GroupTopicCommentReply => 'op_community_topic_plugin_community_topic_comment_reply',
            self::GroupEventCommentReply => 'op_community_topic_plugin_community_event_comment_reply',
        };
    }

    /**
     * OpenPNE 3 stored value → stored value here, for a key whose vocabulary changed; the upgrade copies
     * every other key verbatim, and a value outside the map copies verbatim too.
     *
     * @return array<string, string>|null
     */
    public function op3ValueMap(): ?array
    {
        return match ($this) {
            // 0 and the radio's blank both let members choose (OpenPNE 3 read the row as PHP truthy).
            self::ProfileVisibilityPolicy => [
                '' => ProfileVisibilityPolicy::MemberChoice->value,
                '0' => ProfileVisibilityPolicy::MemberChoice->value,
                '1' => ProfileVisibilityPolicy::Members->value,
                '4' => ProfileVisibilityPolicy::Web->value,
            ],
            default => null,
        };
    }

    /**
     * The Auth group is never copied verbatim: CAPTCHA keeps its fail-closed default whatever OpenPNE 3
     * had, and the registration mode comes from App\Upgrade\Runner\RegistrationModeSelection. The match
     * is exhaustive so a new group must decide for itself.
     */
    public function isMigratedFromOp3(): bool
    {
        return match ($this->group()) {
            SettingGroup::Base, SettingGroup::GadgetLayout, SettingGroup::Design, SettingGroup::Privacy,
            SettingGroup::Diary, SettingGroup::SitePolicy, SettingGroup::GroupBoard,
            SettingGroup::Timeline, SettingGroup::LinkCard => $this->op3SourceName() !== null,
            SettingGroup::Auth, SettingGroup::Surface, SettingGroup::Features,
            SettingGroup::Branding, SettingGroup::LoginScreen, SettingGroup::ModernInsert,
            SettingGroup::Ai, SettingGroup::LandingPage,
            SettingGroup::GroupTalk, SettingGroup::Images, SettingGroup::Stickers, SettingGroup::Theme,
            SettingGroup::Capacity => false,
        };
    }

    /**
     * Only for keys whose default here differs, or may come to differ, from OpenPNE 3's: the upgrade
     * writes this when the source has no row, so the site reads as OpenPNE 3 showed it. Every other key, admin_mail_address
     * included (its OpenPNE 3 default was a placeholder address), falls back to the default here.
     */
    public function op3FormDefault(): ?string
    {
        return match ($this) {
            self::SnsName => 'MySNS',
            // opConfig::get('enable_cmd', 1): a site that never saved the form had it on.
            self::YoutubeEmbedEnabled => '1',
            default => null,
        };
    }

    /**
     * OpenPNE 3 read these straight off sns_config (SnsConfigTable::get), where a NULL value was the
     * value it rendered or tested; every other migrated key went through opConfig::get, which fell
     * to the declared default the way a missing sns_settings row does here.
     */
    public function op3NullValueIsKept(): bool
    {
        return match ($this) {
            // The gadget layouts are read the same way, but a NULL one drew no top or side gadgets,
            // so they land on layoutA instead.
            self::CustomCss, self::FooterBefore, self::FooterAfter,
            self::DiaryAllowWebPublic, self::DiarySearchEnabled,
            self::GroupTopicCommentReply, self::GroupEventCommentReply => true,
            default => false,
        };
    }

    /**
     * A security key (SettingGroup::Auth) returns a fixed fail-closed constant, never a config or env
     * value, so a missing row cannot open registration or drop a check.
     */
    public function default(): mixed
    {
        return match ($this) {
            self::SnsName => (string) config('app.name'),
            self::SnsTitle => '',
            self::AdminMailAddress => (string) config('mail.from.address'),
            self::SurfaceMode => SurfaceMode::tryFrom((string) config('openpne.surface_mode')) ?? SurfaceMode::ModernOnly,
            // Fail-closed, hardcoded (no env tier): a missing row must never open registration or
            // disable the bot challenge.
            self::RegistrationMode => 'invite',
            // Off until an operator decides this deployment should make outbound requests.
            self::LinkCardEnabled => false,
            self::YoutubeEmbedEnabled => true,
            // Off until an operator decides members may create AI accounts here.
            self::AiAccountsEnabled => false,
            // A cap an operator can raise, not a ceiling the code assumes; three is enough for the
            // one-assistant-per-tool case without a single member filling the member directory.
            self::AiAccountLimit => 3,
            // No cap until the host sets one.
            self::MemberCapacity, self::AiAccountCapacity => null,
            self::CaptchaEnabled => true,
            self::RegisterWithoutEmail => false,
            // Off, matching OpenPNE 3's is_allow_web_public_flag_age default — members may not make
            // their age web-public until an admin opts in.
            self::AllowWebPublicAge => false,
            // Off: what a member entered is theirs until the site says otherwise.
            self::AdministratorsEditMembers => false,
            // OpenPNE 3's default 1: every profile page members-only, and no member choice, until an admin opens it.
            self::ProfileVisibilityPolicy => ProfileVisibilityPolicy::Members,
            // On, as OpenPNE 3 shipped it: the switch offers members an audience rather than publishing anything itself.
            self::DiaryAllowWebPublic => true,
            // On, as OpenPNE 3 shipped them: posting and the search screen are open until an admin closes them.
            self::TimelinePostingEnabled, self::DiarySearchEnabled => true,
            self::TimelineNewPostMailDefault, self::DiaryNewPostMailDefault => true,
            // Off, as OpenPNE 3 shipped both update_activity switches.
            self::DiaryAutoTimelinePost, self::GroupAutoTimelinePost => false,
            self::DiarySearchPeriodEnabled => false,
            self::DiarySearchPeriodDays => 30,
            self::GadgetHomeLayout, self::GadgetProfileLayout, self::GadgetLoginLayout => 'layoutA',
            // No custom CSS / HTML insertion until an operator sets it; the footer shows OpenPNE 3's bar.
            self::CustomCss, self::PcHtmlHead, self::PcHtmlTop2, self::PcHtmlTop, self::PcHtmlBottom2,
            self::PcHtmlBottom,
            self::InsertTop2Markdown, self::InsertTopMarkdown, self::InsertBottom2Markdown, self::InsertBottomMarkdown,
            self::ModernHtmlHead, self::ModernHtmlBodyEnd => '',
            self::FooterBefore, self::FooterAfter => self::FOOTER_DEFAULT,
            self::FooterBeforeMarkdown, self::FooterAfterMarkdown => self::FOOTER_MARKDOWN_DEFAULT,
            // On, so an absent row runs the feature until an administrator says otherwise.
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled,
            self::FeatureMcpEnabled, self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled => true,
            self::FeatureUploadFileEnabled => false,
            self::StickerWords => WordSticker::shippedWords(),
            self::StickerLooks => StickerLook::values(),
            // Unbranded until an administrator sets it: the Modern shell keeps its built-in color and
            // both surfaces show the generated icon.
            self::BrandColor, self::BrandLogoFile, self::BrandLogoDarkFile, self::BrandLogoWideFile, self::BrandLogoWideDarkFile,
            self::ClassicLogoFile, self::BrandFaviconFile => '',
            self::BrandFaviconFallback => FaviconFallback::Generated,
            // No message until an administrator writes one; the login screen then shows nothing extra.
            self::LoginMessage => '',
            // Unwritten until an administrator writes them; the pages stay reachable and say so
            // (OpenPNE 3 shipped an "under construction" default in the same spot).
            self::UserAgreement, self::PrivacyPolicy => '',
            // What a fresh install has always served; the upgrade stamps the other for its sites.
            self::ModernHome => ModernHome::Issue,
            self::ModernGroupList => ModernGroupList::Talk,
            self::HomeNotice, self::HomeBlocks, self::ModernMenu, self::SiteLook => '',
            self::LoginMessageFormat, self::UserAgreementFormat, self::PrivacyPolicyFormat, self::HomeNoticeFormat => OperatorTextFormat::Markdown,
            // The quiet end, for the sites that were running before; a new site stores the other
            // (NewSiteSettingsSeeder).
            self::GroupTalkNotifyDefault => GroupTalkNotifyMode::Mentions->value,
            self::GroupTopicCommentReply, self::GroupEventCommentReply => false,
            self::ImageUploadBrowserShrink => true,
            // The default skin, OpenPNE 3's own choice on a fresh install.
            self::ClassicTheme => '',
        };
    }

    /** Validate and coerce an incoming (form) value to this key's typed value. */
    public function coerce(mixed $value): mixed
    {
        // Stored verbatim, no trim: a stylesheet's @charset is only honored at the very start, and a
        // Markdown body may open with an indented code block.
        if (! $this->isFormat() && (in_array($this, [self::HomeNotice, self::SiteLook], true) || in_array($this->group(), [SettingGroup::Design, SettingGroup::ModernInsert, SettingGroup::LoginScreen, SettingGroup::SitePolicy], true))) {
            return is_string($value) ? $value : (string) $value;
        }

        return match ($this) {
            self::CaptchaEnabled, self::RegisterWithoutEmail, self::AllowWebPublicAge, self::AdministratorsEditMembers,
            self::DiaryAllowWebPublic, self::GroupTopicCommentReply, self::GroupEventCommentReply,
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled, self::FeatureMcpEnabled,
            self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled, self::FeatureUploadFileEnabled,
            self::LinkCardEnabled, self::YoutubeEmbedEnabled, self::TimelinePostingEnabled, self::DiarySearchEnabled, self::DiarySearchPeriodEnabled,
            self::DiaryAutoTimelinePost, self::GroupAutoTimelinePost, self::TimelineNewPostMailDefault, self::DiaryNewPostMailDefault,
            self::AiAccountsEnabled, self::ImageUploadBrowserShrink => (bool) $value,
            self::StickerWords => implode("\n", WordSticker::lines((string) $value)) ?: WordSticker::shippedWords(),
            self::StickerLooks => array_values(array_intersect(StickerLook::values(), (array) $value)),
            // A non-numeric submission lands on 0, the safe side of a cap.
            self::AiAccountLimit => (int) (is_string($value) ? trim($value) : $value),
            self::MemberCapacity, self::AiAccountCapacity => self::capacity($value),
            self::DiarySearchPeriodDays => self::clampDays((int) (is_string($value) ? trim($value) : $value)),
            // Normalize to the typed enum; an unknown value fails safe to the install default.
            self::SurfaceMode => $value instanceof SurfaceMode ? $value : (SurfaceMode::tryFrom(is_string($value) ? trim($value) : (string) $value) ?? $this->default()),
            self::ProfileVisibilityPolicy => $value instanceof ProfileVisibilityPolicy ? $value : (ProfileVisibilityPolicy::tryFrom(is_string($value) ? trim($value) : (string) $value) ?? $this->default()),
            self::ModernHome => $value instanceof ModernHome ? $value : (ModernHome::tryFrom(trim((string) $value)) ?? $this->default()),
            self::LoginMessageFormat, self::UserAgreementFormat, self::PrivacyPolicyFormat, self::HomeNoticeFormat => $value instanceof OperatorTextFormat ? $value : (OperatorTextFormat::tryFrom(trim((string) $value)) ?? $this->default()),
            self::ModernGroupList => $value instanceof ModernGroupList ? $value : (ModernGroupList::tryFrom(trim((string) $value)) ?? $this->default()),
            self::BrandFaviconFallback => $value instanceof FaviconFallback ? $value : (FaviconFallback::tryFrom(trim((string) $value)) ?? $this->default()),
            default => is_string($value) ? trim($value) : (string) $value,
        };
    }

    /** Encode a typed value to the stored string `value`. */
    public function encode(mixed $value): string
    {
        return match ($this) {
            self::CaptchaEnabled, self::RegisterWithoutEmail, self::AllowWebPublicAge, self::AdministratorsEditMembers,
            self::DiaryAllowWebPublic, self::GroupTopicCommentReply, self::GroupEventCommentReply,
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled, self::FeatureMcpEnabled,
            self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled, self::FeatureUploadFileEnabled,
            self::LinkCardEnabled, self::YoutubeEmbedEnabled, self::TimelinePostingEnabled, self::DiarySearchEnabled, self::DiarySearchPeriodEnabled,
            self::DiaryAutoTimelinePost, self::GroupAutoTimelinePost, self::TimelineNewPostMailDefault, self::DiaryNewPostMailDefault,
            self::AiAccountsEnabled, self::ImageUploadBrowserShrink => $value ? '1' : '0',
            // The shipped words follow each reader's language, which saving them as they stand would freeze in the administrator's.
            self::StickerWords => $value === WordSticker::shippedWords() ? '' : (string) $value,
            self::StickerLooks => implode(',', (array) $value),
            self::AiAccountLimit, self::DiarySearchPeriodDays => (string) (int) $value,
            self::MemberCapacity, self::AiAccountCapacity => $value === null ? '' : (string) max(0, (int) $value),
            // A backed enum cannot be cast with (string); store its backing value.
            self::SurfaceMode => $value instanceof SurfaceMode ? $value->value : (string) $value,
            self::ProfileVisibilityPolicy => $value instanceof ProfileVisibilityPolicy ? $value->value : (string) $value,
            self::ModernHome => $value instanceof ModernHome ? $value->value : (string) $value,
            self::LoginMessageFormat, self::UserAgreementFormat, self::PrivacyPolicyFormat, self::HomeNoticeFormat => $value instanceof OperatorTextFormat ? $value->value : (string) $value,
            self::ModernGroupList => $value instanceof ModernGroupList ? $value->value : (string) $value,
            self::BrandFaviconFallback => $value instanceof FaviconFallback ? $value->value : (string) $value,
            default => (string) $value,
        };
    }

    /** Decode the stored string `value` to the typed value; an absent value is the default. */
    public function decode(?string $value): mixed
    {
        if ($value === null) {
            return $this->default();
        }

        return match ($this) {
            // Stored string → typed SurfaceMode; an unknown value fails safe to the install default.
            self::SurfaceMode => SurfaceMode::tryFrom($value) ?? $this->default(),
            // An unknown value is the members-only default: never the web, never a member's own choice.
            self::ProfileVisibilityPolicy => ProfileVisibilityPolicy::tryFrom($value) ?? $this->default(),
            self::ModernHome => ModernHome::tryFrom($value) ?? $this->default(),
            // An unknown value is the format that is sanitized.
            self::LoginMessageFormat, self::UserAgreementFormat, self::PrivacyPolicyFormat, self::HomeNoticeFormat => OperatorTextFormat::tryFrom($value) ?? $this->default(),
            self::ModernGroupList => ModernGroupList::tryFrom($value) ?? $this->default(),
            self::BrandFaviconFallback => FaviconFallback::tryFrom($value) ?? $this->default(),
            // Fail-closed: only an explicit '0' disables the challenge; any other stored value keeps
            // it on, mirroring RegistrationMode::current()'s restrictive fallback on a bad value.
            self::CaptchaEnabled => $value !== '0',
            // Only an explicit '1' widens exposure; a malformed stored value is corruption, not consent,
            // and an absent row already returned the default above.
            self::AllowWebPublicAge, self::DiaryAllowWebPublic,
            // Fail closed, like the other opt-in switches: only an explicit '1' turns it on.
            self::RegisterWithoutEmail, self::LinkCardEnabled, self::AiAccountsEnabled, self::FeatureUploadFileEnabled, self::AdministratorsEditMembers,
            self::GroupTopicCommentReply, self::GroupEventCommentReply => $value === '1',
            // A non-numeric stored value is corruption and reads as the shipped cap; a negative one
            // clamps to 0 rather than inverting the comparison it feeds.
            self::AiAccountLimit => is_numeric($value) ? max(0, (int) $value) : $this->default(),
            // '' is the stored form of null; a non-numeric value is corruption and reads as no cap.
            self::MemberCapacity, self::AiAccountCapacity => is_numeric($value) ? max(0, (int) $value) : null,
            self::DiarySearchPeriodDays => is_numeric($value) ? self::clampDays((int) $value) : $this->default(),
            // OpenPNE 3 read all of these as PHP truthy, so '' closes like '0' while any other stored value opens.
            self::TimelinePostingEnabled, self::DiarySearchEnabled, self::DiarySearchPeriodEnabled,
            self::DiaryAutoTimelinePost, self::GroupAutoTimelinePost, self::YoutubeEmbedEnabled => ! in_array($value, ['', '0'], true),
            // Fail-open, the one place that direction is right: only an explicit '0' takes a feature
            // down, so a malformed value cannot black out a module and strand its content.
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled,
            self::FeatureMcpEnabled, self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled => $value !== '0',
            // The same direction: the shrink is on unless an operator turned it off.
            self::ImageUploadBrowserShrink => $value !== '0',
            self::TimelineNewPostMailDefault, self::DiaryNewPostMailDefault => $value !== '0',
            self::StickerWords => $value === '' ? $this->default() : $value,
            // None left that this version knows reads as every look, since a composer without one has nothing to offer.
            self::StickerLooks => array_values(array_intersect(StickerLook::values(), explode(',', $value))) ?: $this->default(),
            // The value is a path segment: a package not on disk, or a name outside OpenPNE 3's rule, reads as the default skin.
            self::ClassicTheme => ClassicThemes::find($value) === null ? '' : $value,
            default => $value,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SnsName => __('SNS name'),
            self::SnsTitle => __('SNS title'),
            self::AdminMailAddress => __('Administrator email address'),
            self::SurfaceMode => __('Surface mode'),
            self::LinkCardEnabled => __('Fetch link previews from other sites'),
            self::YoutubeEmbedEnabled => __('Play YouTube videos on the page'),
            self::AiAccountsEnabled => __('Allow members to create AI accounts'),
            self::AiAccountLimit => __('AI accounts per member'),
            self::RegistrationMode => __('Registration mode'),
            self::CaptchaEnabled => __('Require CAPTCHA'),
            self::RegisterWithoutEmail => __('Let people register without an email address'),
            self::AllowWebPublicAge => __('Allow members to make their age public to the web'),
            self::AdministratorsEditMembers => __('Let administrators edit what members entered'),
            self::ProfileVisibilityPolicy => __('Who can see a member\'s profile page'),
            self::TimelinePostingEnabled => __('Allow members to post %activity%'),
            self::TimelineNewPostMailDefault => __('Mail members about new %activity% posts by default'),
            self::DiaryNewPostMailDefault => __('Mail members about new %diaries% by default'),
            self::DiaryAutoTimelinePost => __('Announce a new %diary% on the %activity%'),
            self::GroupAutoTimelinePost => __('Announce a new %topic% or event on the %activity%'),
            self::DiaryAllowWebPublic => __('Allow members to make %diary% entries public to the web'),
            self::DiarySearchEnabled => __('Offer %diary% search'),
            self::DiarySearchPeriodEnabled => __('Limit %diary% search to recent entries'),
            self::DiarySearchPeriodDays => __('Days that %diary% search covers'),
            self::GadgetHomeLayout => __('Home layout'),
            self::GadgetProfileLayout => __('Profile layout'),
            self::GadgetLoginLayout => __('Login layout'),
            self::CustomCss => __('Custom CSS'),
            self::PcHtmlHead => __('HTML insertion: <head>'),
            self::PcHtmlTop2 => __('HTML insertion: page top (before content)'),
            self::PcHtmlTop => __('HTML insertion: content top'),
            self::PcHtmlBottom2 => __('HTML insertion: page bottom'),
            self::PcHtmlBottom => __('HTML insertion: content bottom'),
            // Chosen by the page's secure_page/insecure_page class (OpenPNE 3 isSecurePage), not the
            // viewer's login state.
            self::FooterBefore, self::FooterBeforeMarkdown => __('Footer (before login, and policy pages)'),
            self::FooterAfter, self::FooterAfterMarkdown => __('Footer (after login)'),
            self::InsertTop2Markdown => __('Page insert: page top (before content)'),
            self::InsertTopMarkdown => __('Page insert: content top'),
            self::InsertBottom2Markdown => __('Page insert: page bottom'),
            self::InsertBottomMarkdown => __('Page insert: content bottom'),
            // A feature toggle is labelled with the feature's own name (App\Support\Feature::label()).
            self::FeatureDiaryEnabled => __('%Diary%'),
            self::FeatureDirectMessageEnabled => __('Message'),
            self::FeatureTimelineEnabled => __('%Activity%'),
            self::FeatureGroupEnabled => __('%Community%'),
            self::FeatureGroupTopicEnabled => __('%Topic%'),
            self::FeatureGroupEventEnabled => __('Event'),
            self::FeatureGroupTalkEnabled => __('Talk'),
            self::FeatureFriendEnabled => __('%Friend%'),
            self::FeatureMcpEnabled => __('MCP server'),
            self::FeatureReactionsEnabled => __('Reactions'),
            self::FeatureBlockEnabled => __('Access block'),
            self::FeatureStickersEnabled => __('Stickers'),
            self::FeaturePollsEnabled => __('Polls'),
            self::FeatureGroupCalendarEnabled => __('Calendar'),
            self::FeatureGroupTodoEnabled => __('To-dos'),
            self::StickerWords => __('Words offered for a sticker'),
            self::StickerLooks => __('Looks offered for a sticker'),
            self::FeatureUploadFileEnabled => __('File upload'),
            self::BrandColor => __('Site color'),
            self::BrandLogoFile => __('Square logo'),
            self::BrandLogoWideFile => __('Wide logo'),
            self::BrandLogoDarkFile, self::BrandLogoWideDarkFile => __('For dark screens (optional)'),
            self::ClassicLogoFile => __('Logo'),
            self::BrandFaviconFile => __('Site icon'),
            self::BrandFaviconFallback => __('Browser-tab icon when no favicon is uploaded'),
            self::LoginMessage => __('Login screen message'),
            self::LoginMessageFormat => __('Format of the login screen message'),
            self::UserAgreement => __('Terms of service'),
            self::UserAgreementFormat => __('Format of the terms of service'),
            self::PrivacyPolicy => __('Privacy policy'),
            self::PrivacyPolicyFormat => __('Format of the privacy policy'),
            self::GroupTalkNotifyDefault => __('Talk notification default'),
            self::GroupTopicCommentReply => __('Reply link on %topic% comments'),
            self::GroupEventCommentReply => __('Reply link on event comments'),
            self::ImageUploadBrowserShrink => __('Shrink pictures in the browser before upload'),
            self::ModernHome => __('Page shown as home'),
            self::ModernGroupList => __('Page a joined %community% opens'),
            self::HomeNotice => __('Home notice'),
            self::HomeNoticeFormat => __('Format of the home notice'),
            self::HomeBlocks => __('Order of the home page'),
            self::ModernMenu => __('Menu'),
            self::SiteLook => __('Look made by an AI'),
            self::ModernHtmlHead => __('End of <head>'),
            self::ModernHtmlBodyEnd => __('Before </body>'),
            self::ClassicTheme => __('Theme'),
            self::MemberCapacity => __('Member capacity'),
            self::AiAccountCapacity => __('AI account capacity'),
        };
    }

    public function isRequired(): bool
    {
        return match ($this) {
            self::SnsName, self::AdminMailAddress, self::ModernHome, self::ModernGroupList => true,
            self::SnsTitle, self::SurfaceMode, self::RegistrationMode, self::CaptchaEnabled, self::RegisterWithoutEmail, self::AllowWebPublicAge, self::ProfileVisibilityPolicy, self::AdministratorsEditMembers,
            self::TimelinePostingEnabled, self::DiaryAllowWebPublic, self::DiarySearchEnabled,
            self::DiaryAutoTimelinePost, self::GroupAutoTimelinePost, self::TimelineNewPostMailDefault, self::DiaryNewPostMailDefault,
            self::DiarySearchPeriodEnabled, self::DiarySearchPeriodDays, self::LinkCardEnabled, self::YoutubeEmbedEnabled,
            self::AiAccountsEnabled, self::AiAccountLimit,
            self::GadgetHomeLayout, self::GadgetProfileLayout, self::GadgetLoginLayout,
            self::CustomCss, self::PcHtmlHead, self::PcHtmlTop2, self::PcHtmlTop, self::PcHtmlBottom2,
            self::PcHtmlBottom, self::FooterBefore, self::FooterAfter,
            self::InsertTop2Markdown, self::InsertTopMarkdown, self::InsertBottom2Markdown, self::InsertBottomMarkdown,
            self::FooterBeforeMarkdown, self::FooterAfterMarkdown, self::ModernHtmlHead, self::ModernHtmlBodyEnd,
            self::FeatureDiaryEnabled, self::FeatureDirectMessageEnabled, self::FeatureTimelineEnabled,
            self::FeatureGroupEnabled, self::FeatureGroupTopicEnabled, self::FeatureGroupEventEnabled,
            self::FeatureGroupTalkEnabled, self::FeatureFriendEnabled, self::FeatureMcpEnabled,
            self::FeatureReactionsEnabled, self::FeatureBlockEnabled, self::FeatureStickersEnabled, self::FeaturePollsEnabled, self::FeatureGroupCalendarEnabled, self::FeatureGroupTodoEnabled, self::FeatureUploadFileEnabled,
            self::BrandColor, self::BrandLogoFile, self::BrandLogoDarkFile, self::BrandLogoWideFile, self::BrandLogoWideDarkFile,
            self::ClassicLogoFile, self::BrandFaviconFile, self::BrandFaviconFallback,
            self::LoginMessage, self::LoginMessageFormat, self::UserAgreement, self::UserAgreementFormat, self::PrivacyPolicy, self::PrivacyPolicyFormat, self::HomeNotice, self::HomeNoticeFormat, self::HomeBlocks, self::ModernMenu, self::SiteLook,
            self::GroupTalkNotifyDefault, self::GroupTopicCommentReply, self::GroupEventCommentReply,
            self::ImageUploadBrowserShrink, self::ClassicTheme, self::StickerWords, self::StickerLooks,
            self::MemberCapacity, self::AiAccountCapacity => false,
        };
    }

    public function isEmail(): bool
    {
        return $this === self::AdminMailAddress;
    }

    public function maxLength(): int
    {
        return 255;
    }

    /**
     * Maximum stored size in BYTES. The Design CSS/HTML, the Modern inserts, the login screen message,
     * the policy bodies and the home notice are multi-line free text bounded only by the `sns_settings.value`
     * TEXT column (65535 bytes, matching OpenPNE 3's sns_config.value), so they are validated by
     * byte length, not the char-count maxLength() the short identity fields use.
     */
    public function maxBytes(): int
    {
        if ($this === self::SiteLook) {
            return SiteLook::MAX_BYTES;
        }
        if (in_array($this, [self::HomeNotice, self::HomeBlocks, self::ModernMenu], true)) {
            return 65535;
        }

        return match ($this->group()) {
            SettingGroup::Design, SettingGroup::ModernInsert, SettingGroup::LoginScreen, SettingGroup::SitePolicy => 65535,
            default => $this->maxLength(),
        };
    }

    /** Where the format of this text is kept (App\Support\OperatorText), or null for one without a choice. */
    public function formatKey(): ?self
    {
        return match ($this) {
            self::HomeNotice => self::HomeNoticeFormat,
            self::LoginMessage => self::LoginMessageFormat,
            self::UserAgreement => self::UserAgreementFormat,
            self::PrivacyPolicy => self::PrivacyPolicyFormat,
            default => null,
        };
    }

    private function isFormat(): bool
    {
        return in_array($this, [self::HomeNoticeFormat, self::LoginMessageFormat, self::UserAgreementFormat, self::PrivacyPolicyFormat], true);
    }

    /** The Markdown key that stands in for this operator-HTML key, or null: `<head>` content has no Markdown form. */
    public function markdownCounterpart(): ?self
    {
        return match ($this) {
            self::PcHtmlTop2 => self::InsertTop2Markdown,
            self::PcHtmlTop => self::InsertTopMarkdown,
            self::PcHtmlBottom2 => self::InsertBottom2Markdown,
            self::PcHtmlBottom => self::InsertBottomMarkdown,
            self::FooterBefore => self::FooterBeforeMarkdown,
            self::FooterAfter => self::FooterAfterMarkdown,
            default => null,
        };
    }

    public function isOperatorMarkdown(): bool
    {
        return in_array($this, [
            self::InsertTop2Markdown, self::InsertTopMarkdown, self::InsertBottom2Markdown, self::InsertBottomMarkdown,
            self::FooterBeforeMarkdown, self::FooterAfterMarkdown,
        ], true);
    }

    /**
     * Keys belonging to a group, in declaration order — what each admin page renders.
     *
     * @return list<self>
     */
    public static function inGroup(SettingGroup $group): array
    {
        return array_values(array_filter(self::cases(), fn (self $key): bool => $key->group() === $group));
    }

    /** null and '' are no cap; anything else is an integer floored at 0. */
    private static function capacity(mixed $value): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return max(0, (int) (is_string($value) ? trim($value) : $value));
    }

    private static function clampDays(int $days): int
    {
        return max(0, min(self::DIARY_SEARCH_PERIOD_MAX_DAYS, $days));
    }

    /** Resolve a key by its OpenPNE 3 source name, or null if none maps from it. */
    public static function fromOp3SourceName(string $name): ?self
    {
        foreach (self::cases() as $key) {
            if ($key->op3SourceName() === $name) {
                return $key;
            }
        }

        return null;
    }
}
