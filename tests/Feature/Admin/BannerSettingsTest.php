<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminOperation;
use App\Models\Banner;
use App\Models\BannerImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BannerSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/banner-settings';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_it_shows_every_placement_and_every_image_and_opening_it_stores_nothing(): void
    {
        $image = BannerImage::factory()->create(['name' => 'Promo']);
        $unnamed = BannerImage::factory()->create(['name' => null]);

        $props = $this->props();

        $this->assertSame(['top_before', 'top_after', 'side_before', 'side_after'], array_keys($props['placements']));
        $this->assertSame(['images'], array_values(array_unique(array_column($props['placements'], 'mode'))));
        $this->assertSame(['Promo', '#'.$unnamed->id], array_column($props['images'], 'name'));
        $this->assertSame(route('banner.image', $image->file->name), $props['images'][0]['url']);
        $this->assertDatabaseCount('banners', 0);
    }

    public function test_images_are_chosen_and_one_deleted_meanwhile_is_left_out(): void
    {
        [$a, $b] = BannerImage::factory()->count(2)->create()->modelKeys();

        $this->put(self::URL, ['top_before_images' => [$a, $b, 999999]])->assertSessionHasNoErrors()->assertRedirect(self::URL);
        $this->assertSame([$a, $b], $this->props()['placements']['top_before']['images']);
        $this->assertEquals(['screen' => 'BannerSettings', 'items' => ['top_before']], AdminOperation::query()->sole()->details);

        $this->put(self::URL, ['top_before_images' => []])->assertSessionHasNoErrors();
        $this->assertSame([], $this->props()['placements']['top_before']['images']);
        $this->assertDatabaseMissing('banners', ['name' => 'top_after']);
    }

    /** Either is there again when the administrator goes back to it. */
    public function test_a_switch_of_the_mode_keeps_the_images_and_the_text(): void
    {
        $banner = Banner::create(['name' => 'top_after', 'markdown' => 'text']);
        $banner->images()->attach(BannerImage::factory()->create());

        foreach (['html', 'images'] as $mode) {
            $this->put(self::URL, ['top_after_mode' => $mode])->assertSessionHasNoErrors();
            $shown = $this->props()['placements']['top_after'];
            $this->assertSame([$mode, 'text', 1], [$shown['mode'], $shown['text'], count($shown['images'])]);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_the_text_is_of_the_mode_in_force_and_the_other_is_never_written(bool $raw): void
    {
        config(['openpne.security.operator_raw_html' => $raw]);
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>old</b>', 'markdown' => 'old']);

        $shown = $this->props()['placements']['top_after'];
        $this->assertSame($raw ? ['<b>old</b>', ''] : ['old', '<b>old</b>'], [$shown['text'], $shown['previousHtml']]);

        $this->put(self::URL, ['top_after_html' => "<i>new</i>\n", 'top_after_markdown' => "  new\n"])->assertSessionHasNoErrors();

        $banner = Banner::where('name', 'top_after')->sole();
        $this->assertSame($raw ? ["<i>new</i>\n", 'old'] : ['<b>old</b>', "  new\n"], [$banner->html, $banner->markdown]);
    }

    /** NULL reads as "not converted yet". */
    public function test_an_emptied_text_is_stored_as_empty_and_one_nobody_wrote_stays_to_be_converted(): void
    {
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>old</b>', 'markdown' => 'old']);
        Banner::create(['name' => 'top_before', 'is_use_html' => true, 'html' => '<b>old</b>']);

        $this->put(self::URL, ['top_after_markdown' => '', 'top_before_mode' => 'images'])->assertSessionHasNoErrors();

        $this->assertSame('', Banner::where('name', 'top_after')->value('markdown'));
        $this->assertNull(Banner::where('name', 'top_before')->value('markdown'));
    }

    public function test_what_the_screen_does_not_offer_is_refused(): void
    {
        $this->put(self::URL, ['top_before_mode' => 'video'])->assertSessionHasErrors('top_before_mode');
        $this->put(self::URL, ['top_before_images' => ['a']])->assertSessionHasErrors('top_before_images.0');
        $this->put(self::URL, ['top_before_markdown' => str_repeat('あ', 21845).'a'])->assertSessionHasErrors('top_before_markdown');
        $this->assertDatabaseCount('banners', 0);
    }

    /** @return array<string, mixed> with the placements by name */
    private function props(): array
    {
        $props = [];
        $this->get(self::URL)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->component('banner-settings', false)->toArray()['props'];
        });

        return [...$props, 'placements' => array_column($props['placements'], null, 'name')];
    }
}
