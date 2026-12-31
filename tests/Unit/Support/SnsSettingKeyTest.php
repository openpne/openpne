<?php

namespace Tests\Unit\Support;

use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Support\FaviconFallback;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use PHPUnit\Framework\TestCase;

class SnsSettingKeyTest extends TestCase
{
    public function test_web_public_age_decodes_fail_closed(): void
    {
        $key = SnsSettingKey::AllowWebPublicAge;

        // `true` widens exposure, so only an explicit '1' enables it; a malformed/empty/absent value
        // must stay off (the opposite direction from CaptchaEnabled's fail-closed-on).
        $this->assertTrue($key->decode('1'));
        $this->assertFalse($key->decode('0'));
        $this->assertFalse($key->decode(''));
        $this->assertFalse($key->decode('x'));
        $this->assertFalse($key->decode(null)); // absent → default
        $this->assertFalse($key->default());
    }

    public function test_web_public_diary_defaults_on_but_decodes_fail_closed(): void
    {
        $key = SnsSettingKey::DiaryAllowWebPublic;

        // Absent is OpenPNE 3's default (on), but a stored value that is neither '1' nor '0' is
        // corruption and reads as off.
        $this->assertTrue($key->decode(null));
        $this->assertTrue($key->default());
        $this->assertTrue($key->decode('1'));
        $this->assertFalse($key->decode('0'));
        $this->assertFalse($key->decode(''));
        $this->assertFalse($key->decode('x'));
    }

    public function test_login_message_is_free_text_bounded_by_the_text_column(): void
    {
        $key = SnsSettingKey::LoginMessage;

        $this->assertSame(SettingGroup::LoginScreen, $key->group());
        $this->assertSame('', $key->default());
        // Stored verbatim, like the design blobs: a leading indent is Markdown syntax, not noise.
        $this->assertSame("  # Hi\n", $key->coerce("  # Hi\n"));
        $this->assertSame(65535, $key->maxBytes());
    }

    public function test_ai_accounts_are_off_until_an_operator_turns_them_on(): void
    {
        $key = SnsSettingKey::AiAccountsEnabled;

        $this->assertSame(SettingGroup::Ai, $key->group());
        $this->assertFalse($key->default());

        // Fail closed, like the other opt-in switches: only an explicit '1' opens creation.
        $this->assertTrue($key->decode('1'));
        $this->assertFalse($key->decode('0'));
        $this->assertFalse($key->decode(''));
        $this->assertFalse($key->decode('x'));
        $this->assertFalse($key->decode(null));
        $this->assertSame('1', $key->encode($key->coerce('1')));
        $this->assertSame('0', $key->encode($key->coerce(false)));
    }

    public function test_the_capacities_are_host_written_and_absent_means_no_cap(): void
    {
        foreach ([SnsSettingKey::MemberCapacity, SnsSettingKey::AiAccountCapacity] as $key) {
            $this->assertSame(SettingGroup::Capacity, $key->group(), $key->value);
            $this->assertNull($key->default(), $key->value);

            // '' is how null is stored; a number reads back as itself, floored at 0.
            $this->assertSame('', $key->encode($key->coerce(null)), $key->value);
            $this->assertSame('', $key->encode($key->coerce(' ')), $key->value);
            $this->assertSame('50', $key->encode($key->coerce(' 50 ')), $key->value);
            $this->assertNull($key->decode(null), $key->value);
            $this->assertNull($key->decode(''), $key->value);
            $this->assertSame(50, $key->decode('50'), $key->value);
            $this->assertSame(0, $key->decode('0'), $key->value);
            $this->assertSame(0, $key->decode('-1'), $key->value);
            // Corruption is not a cap the host set.
            $this->assertNull($key->decode('x'), $key->value);
        }
    }

    public function test_the_ai_account_limit_is_the_registrys_one_integer_key(): void
    {
        $key = SnsSettingKey::AiAccountLimit;

        $this->assertSame(SettingGroup::Ai, $key->group());
        $this->assertSame(3, $key->default());

        // Round-trips as an integer, with whitespace and a numeric string tolerated on the way in.
        $this->assertSame('5', $key->encode($key->coerce(' 5 ')));
        $this->assertSame(5, $key->decode('5'));
        $this->assertSame(0, $key->decode('0'));

        // A stored value that is not a number is corruption rather than a decision, so it reads as
        // the shipped cap; a negative one clamps to "create nothing" instead of inverting the
        // comparison it feeds.
        $this->assertSame(3, $key->decode('x'));
        $this->assertSame(3, $key->decode(''));
        $this->assertSame(3, $key->decode(null));
        $this->assertSame(0, $key->decode('-1'));
    }

    public function test_the_talk_notification_default_is_mentions_until_an_operator_opts_in(): void
    {
        $key = SnsSettingKey::GroupTalkNotifyDefault;

        $this->assertSame(SettingGroup::GroupTalk, $key->group());
        $this->assertFalse($key->isRequired());
        $this->assertSame(GroupTalkNotifyMode::Mentions->value, $key->default());

        // Stored as the plain backing value; what an unreadable one means is GroupTalkNotifyDefault's
        // to answer, not the codec's.
        $this->assertSame('all', $key->encode($key->coerce(' all ')));
        $this->assertSame('all', $key->decode('all'));
        $this->assertSame(GroupTalkNotifyMode::Mentions->value, $key->decode(null));
    }

    public function test_branding_keys_are_unbranded_by_default(): void
    {
        foreach ([SnsSettingKey::BrandColor, SnsSettingKey::BrandLogoFile, SnsSettingKey::BrandLogoDarkFile, SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandLogoWideDarkFile, SnsSettingKey::ClassicLogoFile, SnsSettingKey::BrandFaviconFile] as $key) {
            $this->assertSame(SettingGroup::Branding, $key->group(), $key->value);
            $this->assertSame('', $key->default(), $key->value);
            $this->assertSame('#0088aa', $key->decode('#0088aa'), $key->value);
        }
    }

    public function test_the_favicon_fallback_is_generated_by_default_and_fails_back_to_it(): void
    {
        $key = SnsSettingKey::BrandFaviconFallback;

        $this->assertSame(SettingGroup::Branding, $key->group());
        $this->assertSame(FaviconFallback::Generated, $key->default());
        $this->assertSame(FaviconFallback::None, $key->decode('none'));
        $this->assertSame(FaviconFallback::Generated, $key->decode('garbage'));
        $this->assertSame('none', $key->encode($key->coerce(' none ')));
        $this->assertSame('none', $key->encode(FaviconFallback::None));
    }

    public function test_the_posting_and_search_switches_are_on_by_default_and_read_as_openpne3_truthy(): void
    {
        foreach ([
            [SnsSettingKey::TimelinePostingEnabled, SettingGroup::Timeline],
            [SnsSettingKey::DiarySearchEnabled, SettingGroup::Diary],
        ] as [$key, $group]) {
            $this->assertTrue($key->default(), $key->value);
            $this->assertSame($group, $key->group(), $key->value);
            $this->assertSame('0', $key->encode(false), $key->value);
            // OpenPNE 3 read the row as PHP truthy: '' closed the site like '0', anything else opened it.
            $this->assertFalse($key->decode('0'), $key->value);
            $this->assertFalse($key->decode(''), $key->value);
            $this->assertTrue($key->decode('1'), $key->value);
            $this->assertTrue($key->decode('yes'), $key->value);
        }
    }

    public function test_the_profile_policy_defaults_to_members_only(): void
    {
        $key = SnsSettingKey::ProfileVisibilityPolicy;

        $this->assertSame(ProfileVisibilityPolicy::Members, $key->default());
        $this->assertSame(SettingGroup::Privacy, $key->group());
        $this->assertSame(ProfileVisibilityPolicy::Web, $key->decode('web'));
        $this->assertSame(ProfileVisibilityPolicy::MemberChoice, $key->coerce('member_choice'));
        $this->assertSame(ProfileVisibilityPolicy::Web, $key->coerce(ProfileVisibilityPolicy::Web));
        $this->assertSame('web', $key->encode(ProfileVisibilityPolicy::Web));
        // An unknown stored value, an OpenPNE 3 code the upgrade did not rewrite included, is members-only.
        $this->assertSame(ProfileVisibilityPolicy::Members, $key->decode('4'));
        $this->assertSame(ProfileVisibilityPolicy::Members, $key->decode('everyone'));
    }

    public function test_the_search_period_switch_reads_as_openpne3_truthy(): void
    {
        $key = SnsSettingKey::DiarySearchPeriodEnabled;

        $this->assertFalse($key->default());
        $this->assertFalse($key->decode('0'));
        $this->assertFalse($key->decode(''));
        $this->assertTrue($key->decode('1'));
        $this->assertTrue($key->decode('2'));
    }

    public function test_the_search_period_days_are_clamped_to_a_century(): void
    {
        $key = SnsSettingKey::DiarySearchPeriodDays;

        $this->assertSame(30, $key->default());
        $this->assertSame(30, $key->decode('abc'));
        $this->assertSame(0, $key->decode('-5'));
        $this->assertSame(36500, $key->decode('99999'));
        $this->assertSame(7, $key->decode('7'));
        $this->assertSame(0, $key->coerce('abc'));
        $this->assertSame(36500, $key->coerce('99999'));
        $this->assertSame('7', $key->encode(7));
    }

    public function test_board_comment_reply_links_are_off_by_default(): void
    {
        foreach ([SnsSettingKey::GroupTopicCommentReply, SnsSettingKey::GroupEventCommentReply] as $key) {
            $this->assertFalse($key->default());
            $this->assertSame(SettingGroup::GroupBoard, $key->group());
            $this->assertTrue($key->coerce('1'));
            $this->assertFalse($key->coerce('0'));
            $this->assertSame('1', $key->encode(true));
            // A stored row decodes to a typed bool, and only an explicit '1' switches the link on.
            $this->assertSame(true, $key->decode('1'));
            $this->assertSame(false, $key->decode('0'));
            $this->assertSame(false, $key->decode('yes'));
        }
    }

    public function test_the_announcement_switches_are_off_by_default(): void
    {
        foreach ([SnsSettingKey::DiaryAutoTimelinePost, SnsSettingKey::GroupAutoTimelinePost] as $key) {
            $this->assertFalse($key->default(), $key->value);
            $this->assertSame(SettingGroup::Timeline, $key->group(), $key->value);
            $this->assertSame('1', $key->encode(true), $key->value);
            // OpenPNE 3 read the row as PHP truthy.
            $this->assertFalse($key->decode('0'), $key->value);
            $this->assertFalse($key->decode(''), $key->value);
            $this->assertTrue($key->decode('1'), $key->value);
        }
    }
}
