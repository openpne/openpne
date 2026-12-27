<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use InvalidArgumentException;

/**
 * A warning the run reports: the code is declared on the origin that emits it and registered here,
 * the only place its category is decided. Count is the number the message prints, in that code's
 * own unit, never summed across codes (docs/internals/upgrade.md, "Run report").
 */
final class Warning
{
    public const CODE_PATTERN = '/^W-[A-Z0-9]+(?:-[A-Z0-9]+)*$/';

    public const DROPPED = 'dropped';

    public const REWRITTEN = 'rewritten';

    public const REVIEW = 'review';

    public const ENV = 'env';

    public const UNKNOWN = 'unknown';

    /** @var array<string, string> code => category */
    public const CATEGORY_OF = [
        SourcePreflight::W_ABSENT_PLUGIN => self::DROPPED,
        SourcePreflight::W_UNKNOWN_NAME => self::UNKNOWN,
        SourcePreflight::W_AUTHOR_MISSING => self::REVIEW,
        OrphanRowPreflight::W_ORPHAN_ROW => self::DROPPED,
        LeftPluginPreflight::W_NOT_COPIED => self::DROPPED,
        ProfileAnswerPreflight::W_UNFIT => self::DROPPED,
        NavigationPreflight::W_HIDDEN => self::DROPPED,
        EmojiTransform::W_NO_ROOM => self::REVIEW,
        UncopiedSettingsNotice::W_SETTING_IN_ENV => self::ENV,
        UncopiedSettingsNotice::W_SETTING_UNREADABLE => self::ENV,
        UncopiedSettingsNotice::W_SETTING_NULL => self::REVIEW,
        UncopiedSettingsNotice::W_SETTING_IGNORED_BY_PLUGIN => self::REVIEW,
        UncopiedSettingsNotice::W_SETTING_PLUGIN_UNRECORDED => self::REVIEW,
        MailTemplatePreflight::W_INERT_LOCALE => self::REVIEW,
        MailTemplatePreflight::W_BROKEN => self::REVIEW,
        MailTemplatePreflight::W_DEGRADED => self::REVIEW,
        ActivityPreflight::W_DEEP_REPLY => self::REWRITTEN,
        ActivityPreflight::W_DANGLING_REPLY => self::REWRITTEN,
        ActivityPreflight::W_CROSS_SCOPE_REPLY => self::REWRITTEN,
        ActivityPreflight::W_UNRESOLVABLE_REPLY => self::DROPPED,
        ActivityPreflight::W_OTHER_SCOPE => self::DROPPED,
        ActivityPreflight::W_ORPHAN_GROUP_THREAD => self::DROPPED,
        ActivityPreflight::W_NON_MEMBERS_GROUP_THREAD => self::DROPPED,
        ActivityPreflight::W_URI_ONLY_IMAGE => self::DROPPED,
        ActivityPreflight::W_TEMPLATE_RENDERED => self::REWRITTEN,
        ActivityPreflight::W_TEMPLATE_DROPPED => self::DROPPED,
        ActivityPreflight::W_TEMPLATE_UNKNOWN => self::REVIEW,
        NicePreflight::W_UNMIGRATED_ACTIVITY => self::DROPPED,
        NicePreflight::W_GONE_TARGET => self::DROPPED,
        NicePreflight::W_UNINSTALLED_TARGET => self::DROPPED,
        NicePreflight::W_UNKNOWN_TABLE => self::UNKNOWN,
        UploadFileOwnerPreflight::W_OWNERLESS => self::REVIEW,
        AdminRequestPreflight::W_EARLIER_ADMIN => self::DROPPED,
        FriendPairPreflight::W_ONE_WAY => self::DROPPED,
        TimelinePluginPreflight::W_OFF_WITH_POSTS => self::REVIEW,
        TimelinePluginPreflight::W_PLUGIN_GADGET => self::DROPPED,
        SmartphoneAreaPreflight::W_FREE_AREA => self::DROPPED,
        LoginPreflight::W_MEMBER_EMAIL => self::REVIEW,
        LoginPreflight::W_MEMBER_EMAIL_NON_ASCII => self::REVIEW,
        LoginPreflight::W_MEMBER_EMAIL_UNDELIVERABLE => self::REVIEW,
        LoginPreflight::W_ADMIN_USER_NOT_COPIED => self::DROPPED,
        LoginPreflight::W_MEMBER_NO_EMAIL => self::REVIEW,
        LoginPreflight::W_MEMBER_MOBILE_ADDRESS => self::DROPPED,
        ActivityTemplateTransform::W_KEPT_UNKNOWN => self::REVIEW,
        ActivityTemplateTransform::W_KEPT_BAD_PARAMS => self::REVIEW,
        ActivityTemplateTransform::W_KEPT_NO_LINK => self::REVIEW,
        ActivityTemplateTransform::W_KEPT_UNFIT => self::REVIEW,
        ClassicThemeSelection::W_UNKNOWN_PACKAGE => self::REVIEW,
        ClassicThemeSelection::W_MISSING_PACKAGE => self::REVIEW,
        RegistrationModeSelection::W_UNREADABLE => self::REVIEW,
        HomeNoticeStamp::W_NOT_COPIED => self::REVIEW,
        HomeNoticeStamp::W_TOO_LARGE => self::REVIEW,
        HomeNoticeStamp::W_FROM_SMARTPHONE => self::REVIEW,
        HomeNoticeStamp::W_MARKUP_DROPPED => self::REVIEW,
    ];

    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly ?int $count = null,
    ) {
        if (! isset(self::CATEGORY_OF[$code])) {
            throw new InvalidArgumentException("Unregistered warning code {$code}.");
        }
    }

    public function category(): string
    {
        return self::CATEGORY_OF[$this->code];
    }

    public function line(): string
    {
        return "{$this->code}: {$this->message}";
    }
}
