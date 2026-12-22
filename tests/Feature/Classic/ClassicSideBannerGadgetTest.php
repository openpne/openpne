<?php

namespace Tests\Feature\Classic;

use App\Features\Banner\Actions\StoreBannerImage;
use App\Models\Banner;
use App\Models\BannerImage;
use App\Models\EmailChangeRequest;
use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Services\GadgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ClassicSideBannerGadgetTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, string> $config */
    private function makeGadget(string $name, array $config = []): Gadget
    {
        $gadget = Gadget::create(['context' => 'sidebanner', 'zone' => 'contents', 'name' => $name, 'sort_order' => 0]);
        foreach ($config as $key => $value) {
            GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => $key, 'value' => $value]);
        }
        app(GadgetService::class)->clearCache();

        return $gadget;
    }

    private function addImage(Banner $banner, ?string $url = null, ?string $label = null): BannerImage
    {
        return app(StoreBannerImage::class)(
            UploadedFile::fake()->image('banner.png', 40, 40),
            $url,
            $label,
            [$banner->getKey()],
        );
    }

    /** The rendered HTML of the #sideBanner column (between its open tag and the trailing marker). */
    private function sideBannerColumn(string $html): string
    {
        $open = strpos($html, '<div id="sideBanner">');
        $this->assertNotFalse($open, 'expected the #sideBanner column to be present');
        $close = strpos($html, '<!-- sideBanner -->', $open);

        return substr($html, $open, (int) $close - $open);
    }

    public function test_side_banner_renders_globally_for_a_member(): void
    {
        $member = Member::factory()->create();
        $this->makeGadget('languageSelecterBox');

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('id="sideBanner"', false)
            // OpenPNE 3's bare form: label, colon and a self-submitting select, with no box and no button.
            ->assertSee('data-language-switch', false)
            ->assertSee('<label for="language_culture">', false)
            ->assertDontSee('class="dparts box"', false)
            ->assertSee('English');
    }

    public function test_the_language_box_returns_to_a_page_opened_by_a_mailed_link(): void
    {
        $this->makeGadget('languageSelecterBox');
        $raw = str_repeat('a', 40);
        $hash = hash('sha256', $raw);
        RegistrationToken::create(['email' => 'newcomer@example.com', 'token' => $hash, 'created_at' => now()]);
        EmailChangeRequest::create([
            'member_id' => Member::factory()->create()->id, 'new_email' => 'new@example.com', 'token' => $hash,
            'cancel_token' => $hash, 'created_at' => now(),
        ]);
        $this->get('/login')->assertOk();

        foreach ([
            route('password.reset', ['token' => 'the-token', 'email' => 'a+b@example.com']),
            route('register.form', ['token' => $raw]),
            route('member.config.email.confirm', ['token' => $raw]),
            route('member.config.email.cancel', ['token' => $raw]),
        ] as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            $this->assertSame(1, preg_match('~data-language-switch>.*?name="return" value="([^"]*)"~s', $this->sideBannerColumn($html), $field), $page);

            $this->post('/locale', ['locale' => 'en', 'return' => html_entity_decode($field[1])])->assertRedirect($page);
        }
    }

    public function test_the_language_box_names_its_page_as_this_site_writes_urls_and_only_on_a_get(): void
    {
        $page = '/reset-password/the-token?email=a%40example.com';
        URL::forceScheme('https'); // OPENPNE_FORCE_HTTPS behind a proxy PHP does not trust
        $this->app->instance('request', Request::create('http://localhost'.$page));
        $this->assertStringContainsString('value="'.url($page).'"', view('components.classic.return-field')->render());

        $this->app->instance('request', Request::create($page, 'POST'));
        $this->assertStringNotContainsString('<input', view('components.classic.return-field')->render());
    }

    public function test_side_banner_is_public_for_a_guest(): void
    {
        config(['openpne.security.operator_raw_html' => true]);

        // The login page is guest-reachable; the side banner shows there too (global, all PC pages).
        $this->makeGadget('informationBox', ['value' => '<p>Banner notice</p>']);

        $this->get('/login')
            ->assertOk()
            ->assertSee('id="sideBanner"', false)
            ->assertSee('<p>Banner notice</p>', false);
    }

    public function test_no_side_banner_div_when_empty(): void
    {
        $member = Member::factory()->create();

        // No side-banner gadgets: the reserved column is not rendered as an empty float.
        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertDontSee('id="sideBanner"', false);
    }

    public function test_side_banner_gadget_shows_the_after_login_placement_to_a_member(): void
    {
        config(['openpne.security.operator_raw_html' => true]);

        $member = Member::factory()->create();
        $this->makeGadget('sideBanner');
        Banner::create(['name' => 'side_before', 'is_use_html' => true, 'html' => '<div class="side-before">Guest side</div>']);
        Banner::create(['name' => 'side_after', 'is_use_html' => true, 'html' => '<div class="side-promo">Member side</div>']);

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('<div class="side-promo">Member side</div>', false)
            ->assertDontSee('Guest side');
    }

    public function test_side_banner_gadget_shows_the_before_login_placement_to_a_guest(): void
    {
        config(['openpne.security.operator_raw_html' => true]);

        $this->makeGadget('sideBanner');
        Banner::create(['name' => 'side_before', 'is_use_html' => true, 'html' => '<div class="side-promo">Guest side</div>']);
        Banner::create(['name' => 'side_after', 'is_use_html' => true, 'html' => '<div class="side-after">Member side</div>']);

        $this->get('/login')
            ->assertOk()
            ->assertSee('<div class="side-promo">Guest side</div>', false)
            ->assertDontSee('Member side');
    }

    public function test_side_banner_gadget_shows_a_random_image_with_its_link(): void
    {
        $member = Member::factory()->create();
        $this->makeGadget('sideBanner');
        $image = $this->addImage(Banner::create(['name' => 'side_after']), 'https://ad.example.test', 'Promo');

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee(route('banner.image', $image->file->name), false)
            ->assertSee('alt="Promo"', false)
            ->assertSee('<a href="https://ad.example.test" target="_blank" rel="noopener">', false);
    }

    public function test_side_banner_gadget_is_emitted_bare_without_a_wrapper(): void
    {
        config(['openpne.security.operator_raw_html' => true]);

        $member = Member::factory()->create();
        $this->makeGadget('sideBanner');
        Banner::create(['name' => 'side_after', 'is_use_html' => true, 'html' => '<div class="side-promo">Member side</div>']);

        $column = $this->sideBannerColumn(
            $this->actingAs($member)->get('/')->assertOk()->getContent(),
        );

        // OpenPNE 3's op_banner emits the banner with no wrapper — no parts box, no per-gadget id.
        $this->assertStringContainsString('<div class="side-promo">Member side</div>', $column);
        $this->assertStringNotContainsString('parts', $column);
        $this->assertStringNotContainsString('sideBanner_', $column);
    }

    public function test_side_banner_column_stays_when_the_placement_is_unconfigured(): void
    {
        $member = Member::factory()->create();
        // A sideBanner gadget row with no matching Banner placement: the column persists (existing
        // contract), but the gadget contributes nothing.
        $this->makeGadget('sideBanner');

        $column = $this->sideBannerColumn(
            $this->actingAs($member)->get('/')
                ->assertOk()
                ->assertSee('id="sideBanner"', false)
                ->getContent(),
        );

        $this->assertStringNotContainsString('<img', $column);
        $this->assertStringNotContainsString('banner.image', $column);
    }
}
