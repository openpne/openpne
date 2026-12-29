<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

use App\Admin\Look\LookScreen;
use App\Admin\Screen;
use App\Admin\Settings\Screens\DiarySettings;
use App\Admin\Settings\Screens\FeatureSettings;
use App\Admin\Settings\Screens\GroupSettings;
use App\Admin\Settings\Screens\ImageSettings;
use App\Admin\Settings\Screens\LinkCardSettings;
use App\Admin\Settings\Screens\MemberPrivacySettings;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Admin\Settings\Screens\SitePolicySettings;
use App\Admin\Settings\Screens\SnsBaseSettings;
use App\Admin\Settings\Screens\StickerSettings;
use App\Admin\Settings\Screens\TimelineSettings;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingsScreen;
use App\Services\SnsSettingService;
use App\Support\OperatorTextFormat;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * A setting an AI may read and propose to change, drawn and checked as its screen of the panel does. Everything else is out of reach of the
 * tools (docs/internals/ai-proposals.md, "Settings").
 */
final readonly class ProposableSetting
{
    /** Characters of a text an administrator can compare before and after. */
    public const int MAX_TEXT = 10000;

    /**
     * All that is drawn as nothing or turns the rest around, but line breaks and tabs, and what holds an emoji together: the
     * selector after a symbol or before the frame of a key, and the joiner of two symbols.
     */
    private const string UNSEEN = '/(?![\n\t]|(?<=[\p{So}\p{Sm}])\x{FE0F}|\x{FE0F}(?=\x{20E3})|(?<=[\p{So}\x{FE0F}\x{1F3FB}-\x{1F3FF}])\x{200D}(?=\p{So}))'
        .'[\p{C}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}]/u';

    /** @param  class-string<Screen>  $screen */
    private function __construct(public SnsSettingKey $key, public string $screen, private SettingField $field) {}

    /**
     * Every key decides here. Null is for what holds or guards a way in (the mail address of the administrators, the CAPTCHA), what administrators may change of members', what
     * AI may do on the site, a limit the host sets, HTML and CSS, and what is chosen by looking at it.
     *
     * @return class-string<Screen>|null
     */
    private static function screenOf(SnsSettingKey $key): ?string
    {
        return match ($key) {
            SnsSettingKey::SnsName, SnsSettingKey::SnsTitle => SnsBaseSettings::class,
            SnsSettingKey::RegistrationMode => RegistrationSettings::class,
            SnsSettingKey::AllowWebPublicAge, SnsSettingKey::ProfileVisibilityPolicy => MemberPrivacySettings::class,
            SnsSettingKey::TimelinePostingEnabled, SnsSettingKey::TimelineNewPostMailDefault,
            SnsSettingKey::DiaryAutoTimelinePost, SnsSettingKey::GroupAutoTimelinePost => TimelineSettings::class,
            SnsSettingKey::DiaryAllowWebPublic, SnsSettingKey::DiarySearchEnabled, SnsSettingKey::DiarySearchPeriodEnabled,
            SnsSettingKey::DiarySearchPeriodDays, SnsSettingKey::DiaryNewPostMailDefault => DiarySettings::class,
            SnsSettingKey::GroupTalkNotifyDefault, SnsSettingKey::ModernGroupList,
            SnsSettingKey::GroupTopicCommentReply, SnsSettingKey::GroupEventCommentReply => GroupSettings::class,
            SnsSettingKey::StickerWords, SnsSettingKey::StickerLooks => StickerSettings::class,
            SnsSettingKey::ImageUploadBrowserShrink => ImageSettings::class,
            SnsSettingKey::LinkCardEnabled, SnsSettingKey::YoutubeEmbedEnabled => LinkCardSettings::class,
            SnsSettingKey::FeatureDiaryEnabled, SnsSettingKey::FeatureDirectMessageEnabled, SnsSettingKey::FeatureTimelineEnabled,
            SnsSettingKey::FeatureGroupEnabled, SnsSettingKey::FeatureGroupTopicEnabled, SnsSettingKey::FeatureGroupEventEnabled,
            SnsSettingKey::FeatureGroupTalkEnabled, SnsSettingKey::FeatureGroupCalendarEnabled, SnsSettingKey::FeatureGroupTodoEnabled, SnsSettingKey::FeatureFriendEnabled, SnsSettingKey::FeatureReactionsEnabled,
            SnsSettingKey::FeatureBlockEnabled, SnsSettingKey::FeatureStickersEnabled, SnsSettingKey::FeaturePollsEnabled,
            SnsSettingKey::FeatureUploadFileEnabled => FeatureSettings::class,
            SnsSettingKey::UserAgreement, SnsSettingKey::PrivacyPolicy => SitePolicySettings::class,
            SnsSettingKey::LoginMessage, SnsSettingKey::HomeNotice => LookScreen::class,
            SnsSettingKey::AdminMailAddress, SnsSettingKey::CaptchaEnabled, SnsSettingKey::RegisterWithoutEmail, SnsSettingKey::AdministratorsEditMembers,
            SnsSettingKey::FeatureMcpEnabled, SnsSettingKey::AiAccountsEnabled, SnsSettingKey::AiAccountLimit,
            SnsSettingKey::MemberCapacity, SnsSettingKey::AiAccountCapacity,
            SnsSettingKey::CustomCss, SnsSettingKey::PcHtmlHead, SnsSettingKey::PcHtmlTop2, SnsSettingKey::PcHtmlTop,
            SnsSettingKey::PcHtmlBottom2, SnsSettingKey::PcHtmlBottom, SnsSettingKey::FooterBefore, SnsSettingKey::FooterAfter,
            SnsSettingKey::InsertTop2Markdown, SnsSettingKey::InsertTopMarkdown, SnsSettingKey::InsertBottom2Markdown,
            SnsSettingKey::InsertBottomMarkdown, SnsSettingKey::FooterBeforeMarkdown, SnsSettingKey::FooterAfterMarkdown,
            SnsSettingKey::ModernHtmlHead, SnsSettingKey::ModernHtmlBodyEnd,
            SnsSettingKey::SurfaceMode, SnsSettingKey::ClassicTheme, SnsSettingKey::ModernHome, SnsSettingKey::HomeNoticeFormat, SnsSettingKey::LoginMessageFormat, SnsSettingKey::UserAgreementFormat, SnsSettingKey::PrivacyPolicyFormat, SnsSettingKey::HomeBlocks, SnsSettingKey::ModernMenu, SnsSettingKey::SiteLook,
            SnsSettingKey::GadgetHomeLayout, SnsSettingKey::GadgetProfileLayout, SnsSettingKey::GadgetLoginLayout,
            SnsSettingKey::BrandColor, SnsSettingKey::BrandLogoFile, SnsSettingKey::BrandLogoDarkFile, SnsSettingKey::BrandLogoWideFile,
            SnsSettingKey::BrandLogoWideDarkFile, SnsSettingKey::ClassicLogoFile, SnsSettingKey::BrandFaviconFile,
            SnsSettingKey::BrandFaviconFallback => null,
        };
    }

    /** Null as well for one its screen does not show on this site. */
    public static function find(string $name): ?self
    {
        $key = SnsSettingKey::tryFrom($name);
        $screen = $key === null ? null : self::screenOf($key);
        // Of the design screen, the two texts are for the Modern pages.
        if ($screen === null || ! $screen::canAccess() || ($screen === LookScreen::class && ! SurfaceResolver::modernAvailable())) {
            return null;
        }
        $field = is_subclass_of($screen, SettingsScreen::class)
            ? array_find(app($screen)->fields(), static fn (SettingField $field): bool => $field->key === $key)
            : SettingField::textarea($key, rows: 6);

        return $field === null ? null : new self($key, $screen, $field);
    }

    /** As find(), and null as well for one that holds HTML at the moment: what a tool of an AI asks. */
    public static function withinReach(string $name): ?self
    {
        $setting = self::find($name);

        return $setting === null || $setting->holdsHtml() ? null : $setting;
    }

    /** @return list<self> those within reach */
    public static function all(): array
    {
        return array_values(array_filter(array_map(static fn (SnsSettingKey $key): ?self => self::withinReach($key->value), SnsSettingKey::cases())));
    }

    /** Whether a text of an AI put here would be printed as HTML. Under a transaction, $lock holds the answer until its end. */
    public function holdsHtml(bool $lock = false): bool
    {
        $format = $this->key->formatKey();

        return $format !== null && $format->decode(DB::table('sns_settings')->where('key', $format->value)->when($lock, static fn (Builder $row): Builder => $row->lockForUpdate())->value('value')) === OperatorTextFormat::Html;
    }

    /** The value in effect as it would be stored, past every cache. */
    public function current(): string
    {
        return $this->key->encode($this->key->decode(app(SnsSettingService::class)->stored($this->key)));
    }

    /** False, and nothing written, once the value in effect is no longer $before or it is HTML. Called in a transaction. */
    public function change(string $before, string $after): bool
    {
        if ($this->holdsHtml(lock: true)) {
            return false;
        }
        $settings = app(SnsSettingService::class);
        $stored = $settings->stored($this->key);

        return $this->key->encode($this->key->decode($stored)) === $before
            && $settings->putIfUnchanged($this->key, $stored, $this->key->decode($after));
    }

    /** A stored value in the form of the tools: on or off for a switch, several values with commas between. */
    public function read(string $stored): string
    {
        $value = $this->key->decode($stored);

        return match ($this->field->kind) {
            'toggle' => $value ? 'on' : 'off',
            'checks' => implode(',', $value),
            default => self::lines($value instanceof \BackedEnum ? (string) $value->value : (string) $value),
        };
    }

    public function isText(): bool
    {
        return $this->field->kind === 'textarea';
    }

    /** on, off, a number, one of the choices, or the text itself. */
    public function kind(): string
    {
        return match ($this->field->kind) {
            'toggle' => 'switch',
            'choice', 'checks' => $this->field->kind,
            'number' => 'number',
            default => 'text',
        };
    }

    /**
     * The value to store for what an AI wrote, by the rules of the screen.
     *
     * @throws ProposalRefused
     */
    public function accept(string $written): string
    {
        $written = self::lines($written);
        if (mb_strlen($written) > self::MAX_TEXT) {
            throw new ProposalRefused('The text is longer than '.self::MAX_TEXT.' characters.');
        }
        // An administrator compares the texts by eye: nothing may stand in them that is not seen.
        if (preg_match(self::UNSEEN, $written) !== 0 || (! $this->isText() && str_contains($written, "\n"))) {
            throw new ProposalRefused('The value holds characters that cannot be seen, such as control characters, a line break in a name or marks that change the direction of text. Leave them out.');
        }
        $value = match ($this->field->kind) {
            'toggle' => match ($written) {
                'on' => true,
                'off' => false,
                default => throw new ProposalRefused('Give on or off.'),
            },
            'checks' => array_map(Str::trim(...), explode(',', $written)),
            default => $written,
        };
        $validator = Validator::make(['value' => $value], ['value' => $this->field->rules], attributes: ['value' => $this->key->label()]);
        if ($validator->fails()) {
            throw new ProposalRefused($validator->errors()->first().$this->allowed());
        }

        return $this->key->encode($this->key->coerce($value));
    }

    /** Whether the screen would still save it, as an update can narrow what a setting takes. */
    public function takes(string $read): bool
    {
        try {
            $this->accept($read);

            return true;
        } catch (ProposalRefused) {
            return false;
        }
    }

    private function allowed(): string
    {
        $options = $this->options();

        return $options === [] ? '' : ' It takes: '.implode(', ', array_column($options, 'value')).'.';
    }

    /** @return list<array{value: string, label: string, description?: string}> */
    public function options(): array
    {
        return $this->props()['options'] ?? [];
    }

    public function help(): ?string
    {
        return $this->props()['help'];
    }

    /** As the panel names it: the switches of the features are named after the feature alone. */
    public function label(): string
    {
        return $this->screen::getNavigationLabel().' > '.$this->key->label();
    }

    /** The value in the words of its screen, for an administrator. */
    public function wording(string $read): string
    {
        $labels = array_column($this->options(), 'label', 'value');

        return match ($this->field->kind) {
            'toggle' => $read === 'on' ? __('On') : __('Off'),
            'choice', 'checks' => implode(__(', '), array_map(static fn (string $value): string => $labels[$value] ?? $value, explode(',', $read))),
            default => $read,
        };
    }

    /** What the screen says of the value, for a choice. */
    public function meaning(string $read): ?string
    {
        return $this->field->kind === 'choice' ? array_column($this->options(), 'description', 'value')[$read] ?? null : null;
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        return $this->field->toProps(null);
    }

    private static function lines(string $text): string
    {
        return Str::replace(["\r\n", "\r"], "\n", $text);
    }
}
