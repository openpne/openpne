<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Look\LookScreen;
use App\Admin\Settings\Screens\ThemeSettings;
use App\Features\AdminOperations\AdminOperationText;
use App\Features\Home\HomeBlocks;
use App\Files\FileUploader;
use App\Files\GeneratedIcon;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessor;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageTooLargeException;
use App\Http\Middleware\SetLocale;
use App\Models\AdminOperation;
use App\Models\File;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\FaviconFallback;
use App\Support\ModernMenu;
use App\Support\OperatorTextFormat;
use App\Support\SiteLook;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LookScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // The refusals asserted here are GD's: the sidecar takes an animated WebP.
        config()->set('openpne.images.processor', 'gd');
        $this->app->forgetInstance(ImageProcessor::class);
        $this->actingAsAdmin();
    }

    public function test_a_look_an_ai_wrote_is_drawn_on_modern_and_not_in_the_panel(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $look = '{"openpneLook":1,"corners":"round"}';
        $this->postJson('/admin/look/render', ['look' => $look])->assertJsonPath('look.problems', [])
            ->assertJsonPath('look.css', fn (string $css): bool => str_contains($css, '--look-card:1.5rem'));
        // Refused before the save too, or the screen would say that it can be used.
        $this->postJson('/admin/look/render', ['look' => str_repeat('a', SiteLook::MAX_BYTES).$look])
            ->assertJsonPath('look.problems', [__('It is too long. Paste only the JSON object.')]);
        $this->save(['look' => $look])->assertSessionHasNoErrors();

        $this->get('/member/config')->assertSee('--look-card:1.5rem', false);
        $this->get('/admin/look')->assertDontSee('--look-card:1.5rem', false);

        $this->save(['look' => '{"openpneLook":3}'])->assertSessionHasErrors('look');
        $this->get('/member/config')->assertSee('--look-card:1.5rem', false);

        $this->save(['look' => ''])->assertSessionHasNoErrors();
        $this->get('/member/config')->assertDontSee('--look-card:1.5rem', false);
    }

    public function test_a_save_stores_what_was_sent_and_shows_it_again(): void
    {
        $blocks = HomeBlocks::parse('issue:talk,-stories')['issue'];

        $this->save([
            'color' => '#0088AA',
            'makeIcon' => false,
            'home' => 'whats_new',
            'notice' => "  Hello\n\n**all**\n",
            'loginMessage' => 'Welcome',
            'blocks' => ['issue' => $blocks],
        ])->assertSessionHasNoErrors()->assertRedirect('/admin/look')->assertSessionHas('status');

        $saved = $this->saved();
        $this->assertSame('#0088AA', $saved['color']);
        $this->assertFalse($saved['makeIcon']);
        $this->assertSame('whats_new', $saved['home']);
        $this->assertSame(['text' => "  Hello\n\n**all**\n", 'format' => 'markdown'], $saved['notice']);
        $this->assertSame(['text' => 'Welcome', 'format' => 'markdown'], $saved['loginMessage']);
        $this->assertSame($blocks, $saved['blocks']['issue']);

        $operation = AdminOperation::query()->sole();
        $this->assertSame(
            ['brand_color', 'brand_favicon_fallback', 'modern_home', 'home_notice', 'home_blocks', 'login_message'],
            $operation->details['items'],
        );
        $this->assertStringContainsString(LookScreen::getNavigationLabel(), AdminOperationText::headline($operation));
    }

    public function test_what_was_not_sent_is_left_as_another_administrator_has_set_it(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Theirs');
        $this->setSnsSetting(SnsSettingKey::HomeBlocks, 'whats_new:-timeline');
        $theirs = $this->saved()['blocks']['whats_new'];

        $this->save(['loginMessage' => 'Mine', 'blocks' => ['issue' => HomeBlocks::parse('issue:-talk')['issue']]])->assertSessionHasNoErrors();

        $this->assertSame('Theirs', $this->saved()['notice']['text']);
        $this->assertSame($theirs, $this->saved()['blocks']['whats_new']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'brand_color']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'modern_home']);
        $this->assertSame(['home_blocks', 'login_message'], AdminOperation::query()->sole()->details['items']);
    }

    public function test_the_menu_reaches_the_member_pages_without_links_that_lead_nowhere(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $link = static fn (string $id, string $url): array => ['id' => "link-{$id}", 'shown' => true, 'label' => "To {$id}", 'url' => $url, 'icon' => 'map'];
        $menu = ['entries' => [$link('diary', '/diary/list'), $link('shop', 'https://shop.example/'), ['id' => 'messages', 'shown' => false]], 'bar' => ['link-shop', 'notifications']];
        $this->save(['menu' => json_encode($menu)])->assertSessionHasNoErrors();

        $drawn = fn (): array => $this->get('/member/config')->viewData('page')['props']['menu'];
        $this->assertSame(['link-diary', 'link-shop'], array_values(array_filter(array_column($drawn()['entries'], 'id'), static fn (string $id): bool => str_starts_with($id, 'link-'))));
        $this->assertSame(['link-shop', 'notifications'], $drawn()['bar']);

        $this->setSnsSetting(SnsSettingKey::FeatureDiaryEnabled, false);
        $this->assertNotContains('link-diary', array_column($drawn()['entries'], 'id'));

        $this->save(['menu' => json_encode(['entries' => [], 'bar' => ModernMenu::BAR])])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sns_settings', ['key' => 'modern_menu', 'value' => '']);
    }

    /** As an administrator pastes it from the browser's own bar. */
    public function test_a_link_to_this_site_by_its_full_address_is_kept_as_a_path_and_goes_with_its_feature(): void
    {
        config(['openpne.surface_mode' => 'modern_only', 'app.url' => 'http://localhost']);
        $link = ['id' => 'link-a', 'shown' => true, 'label' => 'A', 'url' => 'http://localhost/diary/list?page=2#top', 'icon' => 'map'];
        $this->save(['menu' => json_encode(['entries' => [$link]])])->assertSessionHasNoErrors();
        $this->assertSame('/diary/list?page=2#top', array_column($this->saved()['menu']['entries'], 'url', 'id')['link-a']);

        $this->setSnsSetting(SnsSettingKey::FeatureDiaryEnabled, false);
        $this->assertNotContains('link-a', array_column($this->get('/member/config')->viewData('page')['props']['menu']['entries'], 'id'));
        $this->postJson('/admin/look/render', ['links' => ['http://localhost/diary/list', '/nowhere', 'https://example.com/']])
            ->assertJsonPath('hiddenLinks', ['http://localhost/diary/list' => 'FeatureOff', '/nowhere' => 'BrokenLink']);
    }

    #[DataProvider('refusedMenus')]
    public function test_a_menu_with_a_link_that_cannot_be_used_is_refused_whole(string $menu): void
    {
        $this->save(['menu' => $menu])->assertSessionHasErrors('menu');
        $this->assertDatabaseMissing('sns_settings', ['key' => 'modern_menu']);
    }

    /** @return array<string, array{string}> */
    public static function refusedMenus(): array
    {
        $with = static fn (array ...$links): array => [(string) json_encode(['entries' => array_map(static fn (array $link, int $n): array => [...['id' => "link-{$n}", 'shown' => true, 'label' => 'A', 'url' => '/', 'icon' => 'link'], ...$link], $links, array_keys($links))])];

        return [
            'not JSON' => ['x'],
            'not a menu' => ['3'],
            'no name' => $with(['label' => ' ']),
            'a script' => $with(['url' => 'javascript:alert(1)']),
            'another host by a slash' => $with(['url' => '//evil.example']),
            'no such page' => $with(['url' => '/nowhere/at/all']),
            'the sign-out, which is no page' => $with(['url' => '/logout']),
            'half an address' => $with(['url' => 'https://']),
            'a port that is none' => $with(['url' => 'https://a:99999/']),
            'no such page, by the full address' => $with(['url' => 'http://localhost/nowhere/at/all']),
            'the sign-out, by the full address' => $with(['url' => 'http://localhost/logout']),
            'an id that is a list' => $with(['id' => ['x']]),
            'an address that is a list' => $with(['url' => ['/']]),
            'one too many' => $with(...array_fill(0, ModernMenu::MAX_LINKS + 1, [])),
        ];
    }

    public function test_a_text_is_emptied_a_color_taken_back_and_the_shipped_order_stored_as_nothing(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Old');
        $this->setSnsSetting(SnsSettingKey::BrandColor, '#112233');
        $this->setSnsSetting(SnsSettingKey::HomeBlocks, 'issue:-talk');

        $this->save(['notice' => '', 'color' => '', 'blocks' => HomeBlocks::parse('')])->assertSessionHasNoErrors();

        $this->assertNull(brand_color());
        foreach (['home_notice', 'brand_color', 'home_blocks'] as $key) {
            $this->assertDatabaseHas('sns_settings', ['key' => $key, 'value' => '']);
        }
    }

    /** As a form with files sends it. */
    public function test_the_line_ends_of_a_text_are_stored_as_they_were_written(): void
    {
        $this->save(['notice' => "a\r\nb"])->assertSessionHasNoErrors();

        $this->assertSame("a\nb", $this->saved()['notice']['text']);
    }

    /** @return array<string, array{string, string}> */
    public static function texts(): array
    {
        return ['notice' => ['notice', 'home_notice'], 'login screen message' => ['loginMessage', 'login_message']];
    }

    #[DataProvider('texts')]
    public function test_a_text_is_written_as_html_only_where_the_host_allows_it(string $name, string $key): void
    {
        $this->assertFalse($this->props()['html'][$name]['offered']);
        $this->save([$name => '<b>a</b>', "{$name}Format" => 'html'])->assertSessionHasErrors("{$name}Format");
        $this->assertDatabaseMissing('sns_settings', ['key' => $key]);

        config(['openpne.security.operator_raw_html' => true]);
        $this->assertTrue($this->props()['html'][$name]['offered']);
        $this->save([$name => '<b>a</b>', "{$name}Format" => 'html'])->assertSessionHasNoErrors();
        $this->assertSame(['text' => '<b>a</b>', 'format' => 'html'], $this->saved()[$name]);
        $this->save([$name => '', "{$name}Format" => 'html'])->assertSessionHasNoErrors();
        $this->assertSame(['text' => '', 'format' => 'html'], $this->saved()[$name]);
        $this->assertSame([$key, "{$key}_format"], AdminOperation::query()->oldest('id')->first()->details['items']);

        // No longer allowed: what is in use can be corrected or left.
        config(['openpne.security.operator_raw_html' => false]);
        $this->assertTrue($this->props()['html'][$name]['offered']);
        $this->assertStringContainsString('no longer allows HTML', $this->props()['html'][$name]['help']);
        $this->save([$name => '<i>a</i>', "{$name}Format" => 'html'])->assertSessionHasNoErrors();
        $this->save([$name => 'a', "{$name}Format" => 'markdown'])->assertSessionHasNoErrors();
        $this->assertFalse($this->props()['html'][$name]['offered']);
    }

    /** Its administrator saw a field that takes Markdown. */
    #[DataProvider('texts')]
    public function test_a_text_from_a_page_that_knows_no_format_is_markdown(string $name, string $key): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::from($key), '<b>a</b>');
        $this->setSnsSetting(SnsSettingKey::from("{$key}_format"), OperatorTextFormat::Html);

        $this->save(["{$name}Format" => 'markdown', 'color' => ''])->assertSessionHasNoErrors();
        $this->assertSame('html', $this->saved()[$name]['format']);

        $this->save([$name => '**a** <script>'])->assertSessionHasNoErrors();
        $this->assertSame(['text' => '**a** <script>', 'format' => 'markdown'], $this->saved()[$name]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        return [
            'no color' => [['color' => 'cornflower'], 'color'],
            'a color with more behind it' => [['color' => "#112233\n"], 'color'],
            'an unknown home' => [['home' => 'nowhere'], 'home'],
            // One byte over the TEXT column, which a count of characters would let through.
            'a notice over the column' => [['notice' => str_repeat('あ', 21845).'a'], 'notice'],
            'a message over the column' => [['loginMessage' => str_repeat('あ', 21845).'a'], 'loginMessage'],
            'a list for a text' => [['notice' => ['a']], 'notice'],
            'the blocks of no page' => [['blocks' => ['nowhere' => []]], 'blocks'],
            'a block that is none' => [['blocks' => ['issue' => ['talk']]], 'blocks.issue.0'],
            'a block without its state' => [['blocks' => ['issue' => [['id' => 'talk']]]], 'blocks.issue.0.shown'],
            'a picture of no place' => [['logos' => ['footer' => '']], 'logos'],
            'a text for a picture' => [['logos' => ['square' => 'x']], 'logos.square'],
        ];
    }

    /** @param  array<string, mixed>  $values */
    #[DataProvider('refused')]
    public function test_what_the_screen_does_not_offer_is_refused(array $values, string $error): void
    {
        $before = DB::table('sns_settings')->orderBy('key')->pluck('value', 'key')->all();

        $this->save($values)->assertSessionHasErrors($error);

        $this->assertSame($before, DB::table('sns_settings')->orderBy('key')->pluck('value', 'key')->all());
    }

    public function test_a_wide_logo_and_its_dark_version_are_stored_and_go_together(): void
    {
        $this->save(['logos' => ['wide' => UploadedFile::fake()->image('wide.png', 400, 80), 'wideDark' => UploadedFile::fake()->image('dark.png', 400, 80)]])->assertSessionHasNoErrors();

        $logo = brand_logo(SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandLogoWideDarkFile);
        $this->assertNotSame($logo['url'], $logo['darkUrl']);
        $this->assertSame($logo['darkUrl'], $this->saved()['logos']['wideDark']);

        [$square, $icon] = $this->storePictures();
        $this->save(['logos' => ['wide' => '', 'wideDark' => '']])->assertSessionHasNoErrors();
        $this->assertNull($this->saved()['logos']['wide']);
        $this->assertEqualsCanonicalizing([$square->name, $icon->name], File::pluck('name')->all());
    }

    /** The Classic logo is in the same group and belongs to the Theme page. */
    public function test_a_save_keeps_every_picture_it_does_not_name(): void
    {
        [$square, $icon] = $this->storePictures();
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'classic-token');

        $this->save(['color' => '#2563eb'])->assertSessionHasNoErrors();

        foreach (['brand_logo_file' => $square->name, 'brand_favicon_file' => $icon->name, 'classic_logo_file' => 'classic-token'] as $key => $token) {
            $this->assertSame($token, DB::table('sns_settings')->where('key', $key)->value('value'), $key);
        }
        $this->assertSame(2, File::count());
    }

    /** @return array<string, array{Closure(): UploadedFile, bool}> */
    public static function icons(): array
    {
        return [
            'a square PNG' => [fn (): UploadedFile => UploadedFile::fake()->image('i.png', 64, 64), true],
            'not square' => [fn (): UploadedFile => UploadedFile::fake()->image('i.png', 64, 32), false],
            'a JPEG' => [fn (): UploadedFile => UploadedFile::fake()->image('i.jpg', 64, 64), false],
            'over its own ceiling' => [fn (): UploadedFile => UploadedFile::fake()->image('i.png', 64, 64)->size(1025), false],
        ];
    }

    /** @param  Closure(): UploadedFile  $icon */
    #[DataProvider('icons')]
    public function test_the_site_icon_is_a_small_square_png(Closure $icon, bool $taken): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 20480);

        $response = $this->save(['logos' => ['icon' => $icon()]]);

        $taken ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('logos.icon');
        $this->assertSame($taken, brand_favicon_url() !== null);
    }

    public function test_a_logo_follows_the_configured_cap(): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 123);

        $this->save(['logos' => ['square' => UploadedFile::fake()->image('a.png', 32, 32)->size(124)]])->assertSessionHasErrors('logos.square');
        $this->save(['logos' => ['square' => UploadedFile::fake()->image('a.png', 32, 32)->size(123)]])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{class-string, Closure(): UploadedFile, array<string, mixed>}> */
    public static function unprocessable(): array
    {
        $icon = fn (): UploadedFile => UploadedFile::fake()->image('icon.png', 64, 64);

        return [
            'cut off in its data' => [ImageProcessingException::class, fn (): UploadedFile => UploadedFile::fake()->createWithContent('i.png', substr(self::noisyPng(), 0, 600)), []],
            // Under GD a picture costs 1024 pixels per row up to 1024 wide: the logo is 8 rows, the icon 64.
            'too many pixels' => [ImageTooLargeException::class, $icon, ['openpne.images.max_source_pixels' => 10_000]],
            'no processor' => [ImageProcessorUnavailableException::class, $icon, [
                'openpne.images.processor' => 'imgproxy',
                'openpne.images.imgproxy.url' => 'http://127.0.0.1:1',
                'openpne.images.imgproxy.key' => str_repeat('ab', 32),
                'openpne.images.imgproxy.salt' => str_repeat('cd', 32),
            ]],
        ];
    }

    /**
     * @param  class-string  $says
     * @param  Closure(): UploadedFile  $icon
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('unprocessable')]
    public function test_nothing_of_a_save_is_kept_when_a_picture_is_refused(string $says, Closure $icon, array $config): void
    {
        [$square, $stored] = $this->storePictures();
        Storage::fake('image_spool');
        config()->set($config);
        $this->app->forgetInstance(ImageProcessor::class);

        $this->save(['color' => '#2563eb', 'notice' => 'New', 'logos' => ['square' => UploadedFile::fake()->image('logo.png', 32, 8), 'icon' => $icon()]])
            ->assertSessionHasErrors(['logos' => $says::userMessage()]);

        $this->assertEqualsCanonicalizing([$square->name, $stored->name], File::pluck('name')->all());
        $this->assertSame($square->name, app(SnsSettingService::class)->get(SnsSettingKey::BrandLogoFile));
        $this->assertDatabaseMissing('sns_settings', ['key' => 'brand_color']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
    }

    public function test_the_admin_panel_shows_the_site_icon(): void
    {
        $this->actingAsAdmin()->get('/admin/look')->assertSee(route('favicon.svg', ['v' => app(GeneratedIcon::class)->version()]));

        $this->setSnsSetting(SnsSettingKey::BrandFaviconFallback, FaviconFallback::None);
        $this->get('/admin/look')->assertDontSee('<link rel="icon"', false);

        [, $icon] = $this->storePictures();
        $this->get('/admin/look')->assertSee('<link rel="icon" type="image/png" href="'.route('file.public', ['file' => $icon->name]), false);
    }

    public function test_a_classic_only_site_sets_the_color_and_the_icon_alone(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);
        $this->setSnsSetting(SnsSettingKey::BrandLogoFile, 'kept');

        $props = $this->props();
        $this->assertFalse($props['modern']);
        $this->assertSame([ThemeSettings::getUrl()], array_column($props['links'], 'url'));
        $this->get('/admin/look/preview')->assertForbidden();

        // As sent by a page left open since before the change.
        $this->save(['color' => '#2563eb', 'makeIcon' => false, 'notice' => 'x', 'home' => 'whats_new'])->assertSessionHasNoErrors();
        $this->save(['logos' => ['square' => '']])->assertSessionHasErrors('logos');

        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_color', 'value' => '#2563eb']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_logo_file', 'value' => 'kept']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'modern_home']);
    }

    /** The words Classic and Modern mean nothing where members only ever see one of the two. */
    public function test_the_screen_names_the_looks_only_where_both_are_shown(): void
    {
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'ja']);

        foreach (SurfaceMode::cases() as $mode) {
            $this->setSnsSetting(SnsSettingKey::SurfaceMode, $mode->value);
            $this->assertSame($mode->coexists(), preg_match('/モダン|クラシック/u', (string) $this->props()['note']) === 1, $mode->value);
        }
    }

    public function test_the_addresses_of_the_screens_it_took_the_place_of_lead_here(): void
    {
        foreach (['branding-settings', 'login-screen-settings', 'landing-page-settings'] as $former) {
            $this->get("/admin/{$former}")->assertRedirect('/admin/look');
            $this->put("/admin/{$former}", ['values' => []])->assertStatus(405);
        }
    }

    public function test_the_history_still_names_a_change_made_on_one_of_them(): void
    {
        $operation = new AdminOperation(['operation' => 'settings.changed', 'details' => ['screen' => 'LandingPageSettings', 'items' => []]]);

        $this->assertStringContainsString(LookScreen::getNavigationLabel(), AdminOperationText::headline($operation));
    }

    /** Either home can be previewed, whichever `/` serves, with what stands on `/` alone. */
    public function test_the_preview_is_the_page_as_it_would_be_the_home(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Hello **all**');

        foreach (['issue' => 'home/issue', 'whats_new' => 'dashboard'] as $home => $component) {
            $this->get("/admin/look/preview?page={$home}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->component($component)
                ->where('modernHome', $home)
                ->where('notice.body', 'Hello **all**')
                ->has('blocks')
                ->url('/'));
        }
        $this->assertDatabaseMissing('sns_settings', ['key' => 'modern_home']);
    }

    public function test_the_login_preview_is_a_guest_s(): void
    {
        $this->setSnsSetting(SnsSettingKey::LoginMessage, 'Welcome');

        $this->get('/admin/look/preview?page=login')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/login')
            ->where('auth.user', null)
            ->where('loginMessage.body', 'Welcome'));
    }

    /** A page of the site may be framed by the editor alone, and nothing an operator or a package adds runs beside the panel. */
    public function test_only_the_preview_may_be_framed_and_it_draws_no_insertion(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<script>inserted()</script>');
        $this->setSnsSetting(SnsSettingKey::ModernHtmlBodyEnd, '<script>inserted()</script>');

        $preview = $this->get('/admin/look/preview')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertDontSee('inserted()', false);
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $preview->headers->get('Content-Security-Policy'));
        // The notice is drawn there as written, so its handlers are held by the policy the member's page goes without.
        $this->assertStringContainsString("script-src 'nonce-", (string) $preview->headers->get('Content-Security-Policy'));

        foreach (['/admin/look', '/admin/look/', '/admin/diary-settings'] as $url) {
            $page = $this->get($url)->assertHeader('X-Frame-Options', 'DENY');
            $this->assertStringContainsString("frame-ancestors 'none'", (string) $page->headers->get('Content-Security-Policy'));
        }
    }

    public function test_the_texts_are_printed_as_the_pages_print_them(): void
    {
        $this->postJson('/admin/look/render', ['notice' => "**a**\n<script>x()</script>", 'loginMessage' => ' '])
            ->assertOk()
            ->assertJsonPath('loginMessage', null)
            ->assertJsonPath('notice.bodyHtml', fn (string $html): bool => str_contains($html, '<strong>a</strong>') && ! str_contains($html, '<script'));

        foreach (['notice', 'loginMessage'] as $name) {
            config(['openpne.security.operator_raw_html' => false]);
            $html = [$name => '<b onclick="x()">a</b>', "{$name}Format" => 'html'];
            $this->postJson('/admin/look/render', $html)->assertJsonPath("{$name}.bodyHtml", fn (string $html): bool => ! str_contains($html, 'onclick'));
            config(['openpne.security.operator_raw_html' => true]);
            $this->postJson('/admin/look/render', $html)->assertJsonPath("{$name}.bodyHtml", $html[$name]);
        }
    }

    public function test_none_of_it_answers_a_member_or_a_guest(): void
    {
        $this->freshRequestState();
        auth('member')->logout();
        $requests = fn (): array => [$this->get('/admin/look'), $this->get('/admin/look/preview'), $this->postJson('/admin/look/render'), $this->post('/admin/look', ['color' => '#000000'])];
        foreach ($requests() as $response) {
            $this->assertContains($response->status(), [302, 401, 403]);
        }

        $this->actingAs(Member::factory()->create(), 'member');
        foreach ($requests() as $response) {
            $response->assertForbidden();
        }
        $this->assertDatabaseMissing('sns_settings', ['key' => 'brand_color']);
    }

    /** Coming back from the login to the preview would show a page on which nothing works. */
    public function test_a_refused_preview_is_not_where_a_sign_in_leads(): void
    {
        $this->get('/admin/look');
        $this->get('/admin/look/preview')->assertOk();
        $this->assertSame(url('/admin/look'), session()->previousUrl());

        $this->freshRequestState();
        auth('member')->logout();
        $this->get('/admin/look/preview?page=login')->assertForbidden()->assertSessionMissing('url.intended');

        $this->actingAs(Member::factory()->administrator()->create(), 'member');
        $this->get('/admin/look/preview?page=login')->assertForbidden()->assertSessionMissing('url.intended');
    }

    public function test_an_odd_page_to_preview_is_the_home(): void
    {
        $this->get('/admin/look/preview?page[]=x')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('home/issue'));
    }

    /** @param  array<string, mixed>  $values */
    private function save(array $values): TestResponse
    {
        return $this->from('/admin/look')->post('/admin/look', $values);
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        $props = [];
        $this->get('/admin/look')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->component('look', false)->toArray()['props'];
        });

        return $props;
    }

    /** @return array<string, mixed> */
    private function saved(): array
    {
        return $this->props()['saved'];
    }

    /** @return array{File, File} the square logo and the icon */
    private function storePictures(): array
    {
        $files = [];
        foreach ([SnsSettingKey::BrandLogoFile, SnsSettingKey::BrandFaviconFile] as $key) {
            $files[] = $file = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 32, 32), explicitVisibility: File::VISIBILITY_PUBLIC);
            $this->setSnsSetting($key, $file->name);
        }

        return $files;
    }

    /** Noise, so the compressed data runs long enough to cut inside it. */
    private static function noisyPng(): string
    {
        $image = imagecreatetruecolor(64, 64);
        mt_srand(786);
        for ($x = 0; $x < 64; $x++) {
            for ($y = 0; $y < 64; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
