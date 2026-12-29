<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Admin\Members\InviteMembers;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Captcha\Captcha;
use App\Features\AdminOperations\AdminOperationText;
use App\Features\Auth\RegistrationMode;
use App\Features\Profile\ProfilePageVisibility;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Features\Timeline\TimelineAutoPost;
use App\Features\Timeline\TimelinePosting;
use App\Models\AdminOperation;
use App\Models\Member;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingsScreensTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['openpne.security.operator_raw_html' => true]); // without it one of the screens does not open
        $this->actingAsAdmin();
    }

    /** @return array<string, array{string}> */
    public static function screens(): array
    {
        return array_map(static fn (string $screen): array => [$screen::slug()], self::settingsScreens());
    }

    /** @return array<string, class-string<SettingsScreen>> the screens of plain settings; a form of its own has a test of its own */
    private static function settingsScreens(): array
    {
        return array_filter(AdminApp::settings(), static fn (string $screen): bool => is_subclass_of($screen, SettingsScreen::class));
    }

    /** A setting left out of the screen of its group could be changed nowhere. */
    #[DataProvider('screens')]
    public function test_a_screen_holds_every_setting_of_its_group(string $slug): void
    {
        $screen = AdminApp::settings()[$slug];

        $held = array_keys((new $screen)->rules());
        config(['openpne.security.operator_raw_html' => false]); // where one screen holds others in their place

        $this->assertEqualsCanonicalizing(
            array_column(array_merge(...array_map(SnsSettingKey::inGroup(...), $screen::groups())), 'value'),
            array_values(array_unique([...$held, ...array_keys((new $screen)->rules())])),
        );
    }

    #[DataProvider('screens')]
    public function test_a_screen_saves_what_it_shows_and_an_unchanged_save_is_not_recorded(string $slug): void
    {
        $values = $this->values($slug);

        $this->assertNotSame([], $values);
        $this->put("/admin/{$slug}", $values)->assertSessionHasNoErrors()->assertRedirect("/admin/{$slug}")->assertSessionHas('status');
        $this->assertSame(0, AdminOperation::query()->count());
        $this->assertSame($values, $this->values($slug));
    }

    /** The saved change is read by the site at once, the cache included, and shown again. */
    #[DataProvider('screens')]
    public function test_every_field_of_a_screen_takes_a_change_and_the_history_names_the_screen(string $slug): void
    {
        $changed = [];
        foreach ($this->fields($slug) as $field) {
            $changed[$field['name']] = match ($field['kind']) {
                'toggle' => ! $field['value'],
                'number' => $field['value'] + 1,
                'choice', 'layout' => collect($field['options'])->pluck('value')->first(fn (string $value): bool => $value !== $field['value']),
                'text', 'textarea' => 'a@example.jp', // short enough for a sticker
                'checks' => array_slice($field['value'], 1),
            };
        }

        $this->put("/admin/{$slug}", $changed)->assertSessionHasNoErrors();

        $this->assertSame($changed, $this->values($slug));
        $operation = AdminOperation::query()->sole();
        $this->assertSame(class_basename(AdminApp::settings()[$slug]), $operation->details['screen']);
        $this->assertStringContainsString(AdminApp::settings()[$slug]::getNavigationLabel(), AdminOperationText::headline($operation));
    }

    public function test_only_what_was_sent_is_stored_and_only_what_changed_is_recorded(): void
    {
        $this->put('/admin/diary-settings', ['diary_search_period_enabled' => true, 'diary_search_period_days' => '7'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_search_period_days', 'value' => '7']);
        // Not sent, as by a page from before an update that added it: left as it was, not switched off.
        $this->assertDatabaseMissing('sns_settings', ['key' => 'diary_allow_web_public']);
        $this->assertSame(['diary_search_period_enabled', 'diary_search_period_days'], AdminOperation::query()->sole()->details['items']);
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function refused(): array
    {
        return [
            'an unknown choice' => ['registration-settings', 'registration_mode', 'everyone'],
            'no choice' => ['registration-settings', 'registration_mode', ''],
            'an unknown policy' => ['member-privacy-settings', 'profile_visibility_policy', 'everyone'],
            'below the range' => ['diary-settings', 'diary_search_period_days', '-1'],
            'above the range' => ['ai-settings', 'ai_account_limit', 101],
            'no number' => ['ai-settings', 'ai_account_limit', ''],
            'a blank name' => ['sns-base-settings', 'sns_name', '  '],
            'a long name' => ['sns-base-settings', 'sns_name', str_repeat('あ', 256)],
            'no address' => ['sns-base-settings', 'admin_mail_address', 'not-an-email'],
            'an address with a space' => ['sns-base-settings', 'admin_mail_address', 'info. sns@example.com'],
            // One byte over the TEXT column, which a count of characters would let through.
            'over the column' => ['site-policy-settings', 'user_agreement', str_repeat('あ', 21845).'a'],
            'over the column, on a tier of its own' => ['html-insertion-settings', 'modern_html_head', str_repeat('あ', 21845).'a'],
            'no text' => ['site-policy-settings', 'user_agreement', null],
            'a list for a text' => ['site-policy-settings', 'user_agreement', ['a']],
            'a long word' => ['sticker-settings', 'sticker_words', "fine\n".str_repeat('あ', 13)],
            'too many words' => ['sticker-settings', 'sticker_words', implode("\n", range(1, 21))],
            'no look' => ['sticker-settings', 'sticker_looks', []],
            'an unknown look' => ['sticker-settings', 'sticker_looks', ['pop', 'nope']],
            'not a switch' => ['link-card-settings', 'link_card_enabled', 'maybe'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_value_the_screen_does_not_offer_is_refused(string $slug, string $name, mixed $value): void
    {
        $before = DB::table('sns_settings')->where('key', $name)->value('value');

        $this->put("/admin/{$slug}", [$name => $value])->assertSessionHasErrors($name);

        $this->assertSame($before, DB::table('sns_settings')->where('key', $name)->value('value'));
    }

    public function test_the_defaults_are_the_closed_ones_while_nothing_is_stored(): void
    {
        DB::table('sns_settings')->delete();
        app(SnsSettingService::class)->clearCache();

        $this->assertSame(['registration_mode' => 'invite', 'captcha_enabled' => true, 'register_without_email' => false], $this->values('registration-settings'));
        $this->assertSame(['allow_web_public_age' => false, 'profile_visibility_policy' => 'members', 'administrators_edit_members' => false], $this->values('member-privacy-settings'));
        $this->assertFalse($this->values('link-card-settings')['link_card_enabled']);
        $this->assertSame(['ai_accounts_enabled' => false, 'ai_account_limit' => 3], $this->values('ai-settings'));
    }

    public function test_a_save_reaches_what_reads_the_setting(): void
    {
        $member = Member::factory()->create();
        // Resolved before the save: a decision frozen at boot would stay off.
        $captcha = app(Captcha::class);
        $this->assertFalse($captcha->enabled());

        $this->put('/admin/registration-settings', ['registration_mode' => 'admin_only', 'captcha_enabled' => true]);
        $this->put('/admin/member-privacy-settings', ['profile_visibility_policy' => 'web']);
        $this->put('/admin/timeline-settings', [
            'timeline_posting_enabled' => false,
            'timeline_new_post_mail_default' => false,
            'diary_auto_timeline_post' => true,
            'group_auto_timeline_post' => true,
        ]);

        $this->assertSame(RegistrationMode::AdminOnly, RegistrationMode::current());
        $this->assertTrue($captcha->enabled());
        $this->assertSame(ProfileVisibilityPolicy::Web, ProfilePageVisibility::policy());
        $this->assertFalse(TimelinePosting::enabled());
        $this->assertTrue(TimelineAutoPost::forDiaries());
        $this->assertTrue(TimelineAutoPost::forGroups());
        $this->assertFalse($member->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Mail));
        $this->assertFalse($member->wantsNotification(NotificationKind::TimelineNewPostOnlyFriends, NotificationChannel::Mail));
        $this->assertTrue($member->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Web));
        $this->assertTrue($member->wantsNotification(NotificationKind::DiaryNewPost, NotificationChannel::Mail));
    }

    public function test_the_registration_screen_links_to_the_invitations_while_they_open(): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->get(RegistrationSettings::getUrl())->assertInertia(fn (AssertableInertia $page) => $page
            ->where('links', [['label' => InviteMembers::getNavigationLabel(), 'url' => InviteMembers::getUrl(), 'inApp' => true]]));

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        $this->get(RegistrationSettings::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('links', []));
    }

    public function test_the_image_help_names_the_limits_as_clamped(): void
    {
        config(['openpne.images.max_upload_kilobytes' => 1024, 'openpne.images.max_upload_dimension' => 1600]);

        $this->assertStringContainsString('1,600px', str_replace(' ', '', $this->fields('image-settings')[0]['help']));
        $this->assertStringContainsString('1,024KB', str_replace(' ', '', $this->fields('image-settings')[0]['help']));
    }

    /** What an administrator cannot tell from the label alone: that the server asks other sites, and that a switch leaves accounts running. */
    public function test_the_help_says_what_a_switch_does_beyond_its_label(): void
    {
        foreach (['en', 'ja'] as $locale) {
            app()->setLocale($locale);
            $help = array_map(
                static fn (string $screen): array => array_map(
                    static fn (SettingField $field): ?string => $field->toProps(null)['help'],
                    array_merge(...array_map(static fn (SettingSection $section): array => $section->fields, (new $screen)->sections())),
                ),
                self::settingsScreens(),
            );

            $this->assertSame(__('This site will request the pages members link to, including from private posts and posts limited to %friends%. Those sites can tell the link was shared here. Links to pages on this site are never requested.'), $help['link-card-settings'][0]);
            $this->assertSame(__('Checked only when an account is created. Switching this off stops new ones; the accounts members already own keep working, and their owners can still manage and delete them.'), $help['ai-settings'][0]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function fields(string $slug): array
    {
        $fields = [];
        $this->get("/admin/{$slug}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$fields): void {
            $fields = array_merge(...array_column($page->toArray()['props']['sections'], 'fields'));
        });

        return $fields;
    }

    /** @return array<string, mixed> */
    private function values(string $slug): array
    {
        return array_column($this->fields($slug), 'value', 'name');
    }
}
