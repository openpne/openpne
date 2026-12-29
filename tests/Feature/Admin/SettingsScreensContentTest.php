<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Admin\Items\GroupCategories;
use App\Admin\Look\LookScreen;
use App\Admin\Settings\Screens\BannerSettings;
use App\Admin\Settings\Screens\DesignSettings;
use App\Admin\Settings\Screens\FeatureSettings;
use App\Admin\Settings\Screens\GadgetLayoutSettings;
use App\Admin\Settings\Screens\HtmlInsertionSettings;
use App\Admin\Settings\Screens\ThemeSettings;
use App\Features\Stickers\StickerLook;
use App\Http\Middleware\SetLocale;
use App\Models\AdminOperation;
use App\Services\SnsSettingService;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What single settings screens do beyond {@see SettingsScreensTest}. */
class SettingsScreensContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['openpne.security.operator_raw_html' => true]);
        $this->actingAsAdmin();
    }

    /** @return array<string, array{string, SnsSettingKey}> */
    public static function texts(): array
    {
        return [
            'terms' => ['site-policy-settings', SnsSettingKey::UserAgreement],
            'raw HTML' => ['html-insertion-settings', SnsSettingKey::ModernHtmlBodyEnd],
        ];
    }

    /** The first and last blanks count: they open a code block, and a script may hold them. */
    #[DataProvider('texts')]
    public function test_a_text_is_stored_as_written_up_to_the_column_and_can_be_emptied(string $slug, SnsSettingKey $key): void
    {
        foreach (["    indented code\r\n\r\n- item\n\n", str_repeat('あ', 21845), ''] as $text) {
            $this->putJson("/admin/{$slug}", [$key->value => $text])->assertRedirect();

            $this->assertSame($text, DB::table('sns_settings')->where('key', $key->value)->value('value'));
            $this->assertSame($text, app(SnsSettingService::class)->get($key));
            $this->assertSame($text, $this->field($slug, $key)['value']);
        }
    }

    public function test_a_policy_is_written_as_html_only_where_the_host_allows_it(): void
    {
        $sent = ['user_agreement' => '<b>a</b>', 'user_agreement_format' => 'html'];
        $field = fn (): array => $this->field('site-policy-settings', SnsSettingKey::UserAgreement);

        config(['openpne.security.operator_raw_html' => false]);
        $this->assertFalse($field()['format']['offered']);
        $this->put('/admin/site-policy-settings', $sent)->assertSessionHasErrors('user_agreement_format');
        $this->assertDatabaseMissing('sns_settings', ['key' => 'user_agreement']);

        config(['openpne.security.operator_raw_html' => true]);
        $this->put('/admin/site-policy-settings', $sent)->assertSessionHasNoErrors();
        $this->assertSame(['<b>a</b>', 'html', true], [$field()['value'], $field()['format']['value'], $field()['format']['offered']]);
        $this->assertSame(['user_agreement', 'user_agreement_format'], AdminOperation::query()->sole()->details['items']);

        // A format alone would have a text read as its writer did not mean it, and a page that knows no format sends Markdown.
        $this->put('/admin/site-policy-settings', ['user_agreement_format' => 'markdown'])->assertSessionHasNoErrors();
        $this->assertSame('html', $field()['format']['value']);
        $this->put('/admin/site-policy-settings', ['user_agreement' => '**a**'])->assertSessionHasNoErrors();
        $this->assertSame('markdown', $field()['format']['value']);
    }

    /** The dashboard's step about the initial name goes once an administrator has saved the screen that shows it. */
    public function test_saving_the_basic_settings_as_they_stand_keeps_the_initial_name_on_purpose(): void
    {
        DB::table('sns_settings')->where('key', 'sns_name')->delete();
        config(['app.name' => 'OpenPNE']);
        $this->assertSame(Verdict::Warn, app(SettingsCheck::class)->siteName()->verdict);

        $this->put('/admin/sns-base-settings', [])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(Verdict::Ok, app(SettingsCheck::class)->siteName()->verdict);

        // A name another administrator has given since is not put back.
        DB::table('sns_settings')->where('key', 'sns_name')->update(['value' => 'Harbor']);
        $this->put('/admin/sns-base-settings', ['sns_title' => 'New'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'Harbor']);
    }

    /** @return array<string, array{SurfaceMode, bool}> */
    public static function sites(): array
    {
        $sites = [];
        foreach ([SurfaceMode::ClassicOnly, SurfaceMode::ModernOnly, SurfaceMode::ClassicDefault] as $surface) {
            $sites[$surface->value] = [$surface, false];
            $sites["{$surface->value}, raw"] = [$surface, true];
        }

        return $sites;
    }

    /** A screen without effect stands in no sidebar and link, and neither opens nor saves, one left open before the change included. */
    #[DataProvider('sites')]
    public function test_a_screen_opens_where_its_settings_have_an_effect(SurfaceMode $surface, bool $raw): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $surface->value);
        config(['openpne.security.operator_raw_html' => $raw]);
        $modern = $surface->modernAvailable();
        $closed = array_keys(array_filter([
            GadgetLayoutSettings::class => ! $surface->classicAvailable(),
            ThemeSettings::class => ! $surface->classicAvailable(),
            BannerSettings::class => ! $surface->classicAvailable(),
            DesignSettings::class => ! $surface->classicAvailable(),
            HtmlInsertionSettings::class => ! $modern || ! $raw,
        ]));

        foreach (AdminApp::SETTINGS as $screen) {
            $opens = ! in_array($screen, $closed, true);
            $this->get($screen::getUrl())->assertStatus($opens ? 200 : 403);
            $this->put($screen::getUrl(), ['modern_html_head' => 'x'])->assertStatus($opens ? 303 : 403);
        }
        $this->assertSame($modern && $raw, DB::table('sns_settings')->where('key', 'modern_html_head')->exists());

        $props = $this->props('group-settings');
        $listed = array_column(array_merge(...array_column($this->props('settings')['topics'], 'screens')), 'url');
        foreach (AdminApp::SETTINGS as $screen) {
            $this->assertSame(! in_array($screen, $closed, true), in_array($screen::getUrl(), $listed, true), $screen);
        }
        $this->assertSame([GroupCategories::getUrl()], array_column($props['links'], 'url'));
        if ($modern && $raw) {
            $this->assertSame($surface->classicAvailable() ? [DesignSettings::getUrl()] : [], array_column($this->props('html-insertion-settings')['links'], 'url'));
        }
    }

    /** The words Classic and Modern mean nothing where members only ever see one of the two. */
    public function test_a_single_surface_site_reads_nothing_of_surfaces(): void
    {
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'ja']);
        $slugs = ['html-insertion-settings', 'group-settings'];
        $texts = function (string $slug): string {
            $props = $this->props($slug);

            return json_encode([$props['note'], $props['sections']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        };

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault->value);
        foreach ($slugs as $slug) {
            $this->assertMatchesRegularExpression('/モダン|クラシック/u', $texts($slug), $slug);
        }

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly->value);
        foreach ($slugs as $slug) {
            $this->assertDoesNotMatchRegularExpression('/モダン|クラシック/u', $texts($slug), $slug);
        }

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);
        $this->assertDoesNotMatchRegularExpression('/モダン|クラシック/u', $texts('group-settings'));
    }

    public function test_the_reply_switches_are_neither_shown_nor_saved_where_classic_is_not_served(): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupTopicCommentReply, true);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly->value);
        $this->assertSame(['group_talk_notify_default', 'modern_group_list'], array_column($this->fields('group-settings'), 'name'));

        // As sent by a page left open since before the change.
        $this->put('/admin/group-settings', ['group_talk_notify_default' => 'all', 'group_topic_comment_reply' => false])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_talk_notify_default', 'value' => 'all']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_topic_comment_reply', 'value' => '1']);
    }

    public function test_every_feature_has_its_switch_which_names_what_it_is_part_of_and_leads_to_its_settings(): void
    {
        $fields = array_column($this->fields('feature-settings'), null, 'name');

        foreach (Feature::cases() as $feature) {
            $field = $fields[$feature->settingKey()->value];
            $this->assertSame($feature !== Feature::UploadFile, $field['value'], $feature->value);
            $this->assertSame($feature->parent()?->settingKey()->value, $field['partOf'], $feature->value);
        }
        $this->assertSame([
            'feature_diary_enabled' => 'diary-settings',
            'feature_timeline_enabled' => 'timeline-settings',
            'feature_group_enabled' => 'group-settings',
            'feature_mcp_enabled' => 'ai-settings',
            'feature_reactions_enabled' => 'site-reactions',
            'feature_stickers_enabled' => 'sticker-settings',
        ], array_map(static fn (array $field): string => basename($field['link']['url']), array_filter($fields, static fn (array $field): bool => $field['link'] !== null)));
        $this->assertTrue($fields['feature_group_enabled']['link']['inApp']);
    }

    /** The encode and coerce arms have a default arm, so a key missing from them would store '' and read as on. */
    public function test_every_feature_switched_off_is_off_at_once(): void
    {
        $this->assertTrue(Feature::Diary->enabled()); // read first, so there is a cache to clear

        $this->put(FeatureSettings::getUrl(), array_fill_keys(array_map(static fn (Feature $feature): string => $feature->settingKey()->value, Feature::cases()), false))->assertSessionHasNoErrors();

        foreach (Feature::cases() as $feature) {
            $this->assertDatabaseHas('sns_settings', ['key' => $feature->settingKey()->value, 'value' => '0']);
            $this->assertFalse($feature->enabled(), $feature->value);
        }
    }

    public function test_a_feature_switched_off_takes_what_is_part_of_it_along_and_leaves_its_switch(): void
    {
        $this->put(FeatureSettings::getUrl(), ['feature_group_enabled' => false])->assertSessionHasNoErrors();

        $this->assertFalse(Feature::GroupTopic->enabled());
        $this->assertTrue($this->field('feature-settings', SnsSettingKey::FeatureGroupTopicEnabled)['value']);
    }

    public function test_the_words_and_looks_of_stickers_are_tidied(): void
    {
        $this->put('/admin/sticker-settings', [
            'sticker_words' => " 承知しました　\r\n　\r\nおつかれさまです\r\n承知しました\r\n",
            'sticker_looks' => ['neon', 'pop'],
        ])->assertSessionHasNoErrors();

        $this->assertSame("承知しました\nおつかれさまです", $this->field('sticker-settings', SnsSettingKey::StickerWords)['value']);
        $this->assertSame(['pop', 'neon'], $this->field('sticker-settings', SnsSettingKey::StickerLooks)['value']);
    }

    /** @return array<string, array{?string}> */
    public static function standardWords(): array
    {
        return ['emptied' => ["\n　"], 'saved as they stand' => [null]];
    }

    #[DataProvider('standardWords')]
    public function test_the_standard_words_follow_each_reader_s_language(?string $words): void
    {
        if ($words !== null) {
            $this->setSnsSetting(SnsSettingKey::StickerWords, 'Only this');
        }
        $this->put('/admin/sticker-settings', ['sticker_words' => $words ?? $this->field('sticker-settings', SnsSettingKey::StickerWords)['value']])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'sticker_words', 'value' => '']);
        $this->assertSame(StickerLook::values(), app(SnsSettingService::class)->get(SnsSettingKey::StickerLooks));
        app()->setLocale('en');
        $this->assertStringStartsWith("Got it\n", app(SnsSettingService::class)->get(SnsSettingKey::StickerWords));
    }

    /** A migrated site keeps OpenPNE 3's word for a group, so a name built from a site term would not be the one these point at. */
    public function test_the_upgrade_report_and_its_guide_point_at_the_look_settings_by_their_name(): void
    {
        app()->setLocale('en');
        $name = LookScreen::getNavigationLabel();

        $this->assertSame('Site look settings', $name);
        $this->assertSame(2, substr_count((string) file_get_contents(app_path('Upgrade/Runner/UpgradeRunner.php')), "the {$name} page"));
        $this->assertStringContainsString("the {$name} page", (string) file_get_contents(app_path('Upgrade/Runner/HomeNoticeStamp.php')));
        $this->assertStringContainsString("the {$name} page", (string) file_get_contents(base_path('docs/upgrading-from-openpne3.md')));
    }

    /** @return array<string, mixed> */
    private function props(string $slug): array
    {
        $props = [];
        $this->get("/admin/{$slug}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    /** @return list<array<string, mixed>> */
    private function fields(string $slug): array
    {
        return array_merge(...array_column($this->props($slug)['sections'], 'fields'));
    }

    /** @return array<string, mixed> */
    private function field(string $slug, SnsSettingKey $key): array
    {
        return array_column($this->fields($slug), null, 'name')[$key->value];
    }
}
