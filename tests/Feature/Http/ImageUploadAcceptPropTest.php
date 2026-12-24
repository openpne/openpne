<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Files\GdImageProcessor;
use App\Files\ImageIntake;
use App\Files\ImageProcessor;
use App\Files\ImageSourceLimit;
use App\Files\ImageSpec;
use App\Files\ImageUploadPolicy;
use App\Files\ProcessedImage;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Both surfaces take their `<input accept>` from the processor, so a picker never offers what the server refuses. */
class ImageUploadAcceptPropTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_shared_prop_and_the_helper_follow_the_processor(): void
    {
        $member = Member::factory()->create();
        $this->app->instance(ImageProcessor::class, new GdImageProcessor);

        $this->assertSame('image/jpeg,image/png,image/gif,image/webp', image_upload_accept());
        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('imageUpload.accept', 'image/jpeg,image/png,image/gif,image/webp'));

        $this->app->instance(ImageProcessor::class, $this->sidecarLike());

        $this->assertStringContainsString('image/heic', image_upload_accept());
        $this->assertStringContainsString('.avif', image_upload_accept());
        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('imageUpload.accept', ImageIntake::imgproxy()->accept()));
    }

    public function test_the_shared_prop_carries_the_shrink_thresholds_until_the_site_switches_them_off(): void
    {
        $member = Member::factory()->create();
        config(['openpne.images.browser_shrink' => ['max_edge' => 1600, 'as_picked_edge' => 1400, 'whole_jpeg_kb' => 700, 'whole_png_kb' => 900, 'elongated_short_edge' => 1000, 'elongated_long_edge' => 4000, 'passthrough_kb' => 1024, 'jpeg_quality' => 75]]);

        $this->app->instance(ImageProcessor::class, new GdImageProcessor);
        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('imageUpload.shrink', ['maxEdge' => 1600, 'asPickedEdge' => 1400, 'whole' => ['side' => 5000, 'pixels' => 12600000, 'jpegBytes' => 716800, 'pngBytes' => 921600], 'pixels' => ['most' => 12600000, 'row' => 1024], 'elongated' => ['shortEdge' => 1000, 'longEdge' => 4000], 'passthroughBytes' => 1048576, 'maxBytes' => 5242880, 'quality' => 0.75, 'keepsFrames' => false]));

        // A threshold above the upload rules' own would send a picture those rules then refuse; the
        // per-side rule is the in-process processor's alone.
        config(['openpne.images.max_upload_kilobytes' => 512, 'openpne.images.max_upload_dimension' => 1200]);
        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('imageUpload.shrink', ['maxEdge' => 1200, 'asPickedEdge' => 1200, 'whole' => ['side' => 1200, 'pixels' => 2457600, 'jpegBytes' => 524288, 'pngBytes' => 524288], 'pixels' => ['most' => 2457600, 'row' => 1024], 'elongated' => ['shortEdge' => 1000, 'longEdge' => 1200], 'passthroughBytes' => 524288, 'maxBytes' => 524288, 'quality' => 0.75, 'keepsFrames' => false]));
        $this->app->instance(ImageProcessor::class, $this->sidecarLike());
        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('imageUpload.shrink', ['maxEdge' => 1600, 'asPickedEdge' => 1400, 'whole' => ['side' => 5000, 'pixels' => 12600000, 'jpegBytes' => 524288, 'pngBytes' => 524288], 'pixels' => ['most' => 50000000, 'row' => 1], 'elongated' => ['shortEdge' => 1000, 'longEdge' => 4000], 'passthroughBytes' => 524288, 'maxBytes' => 524288, 'quality' => 0.75, 'keepsFrames' => true]));

        DB::table('sns_settings')->updateOrInsert(['key' => SnsSettingKey::ImageUploadBrowserShrink->value], ['value' => '0']);
        app(SnsSettingService::class)->clearCache();

        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('imageUpload.shrink', null)
                ->where('imageUpload.crop', ['maxBytes' => 524288, 'quality' => 0.75]));
    }

    public function test_an_elongated_picture_is_never_shrunk_to_more_than_the_processor_decodes(): void
    {
        $this->app->instance(ImageProcessor::class, new GdImageProcessor);
        $this->assertSame(['shortEdge' => 1200, 'longEdge' => 5000], ImageUploadPolicy::elongated(PHP_INT_MAX));

        // 128M without OPcache, where the pixel limit is above what memory_limit holds.
        $held = ImageSourceLimit::heldPixels('128M', bundledGd: true, opcache: false);
        $this->assertLessThan(ImageSourceLimit::pixels(), $held);
        $long = ImageUploadPolicy::elongated($held)['longEdge'];
        $this->assertGreaterThan(3000, $long);
        $this->assertLessThanOrEqual($held, ImageIntake::gdPixelCost(1200, $long));
        $this->assertSame(PHP_INT_MAX, ImageSourceLimit::heldPixels('128M', bundledGd: false));
        $this->assertSame(PHP_INT_MAX, ImageSourceLimit::heldPixels('-1', bundledGd: true));

        config(['openpne.images.max_source_pixels' => 8_000_000]);
        ['shortEdge' => $short, 'longEdge' => $long] = ImageUploadPolicy::elongated(PHP_INT_MAX);
        $this->assertSame(1200, $short);
        $this->assertGreaterThan(3800, $long);
        $this->assertLessThanOrEqual(8_000_000, max(ImageIntake::gdPixelCost($short, $long), ImageIntake::gdPixelCost($long, $short)));

        // Where not even the plain edge fits, the elongated rule adds nothing to it.
        config(['openpne.images.max_source_pixels' => 1_000_000]);
        $this->assertSame(['shortEdge' => 1200, 'longEdge' => 2048], ImageUploadPolicy::elongated(PHP_INT_MAX));
    }

    public function test_a_photo_is_shrunk_further_where_the_memory_does_not_hold_the_shipped_edge(): void
    {
        $this->app->instance(ImageProcessor::class, new GdImageProcessor);
        $this->assertSame(2560, ImageUploadPolicy::maxEdge(PHP_INT_MAX));
        $this->assertSame(2560, ImageUploadPolicy::maxEdge(ImageSourceLimit::heldPixels('128M', bundledGd: true, opcache: true)));
        $this->assertSame(2048, ImageUploadPolicy::maxEdge(ImageSourceLimit::heldPixels('64M', bundledGd: true, opcache: true)));

        $this->app->instance(ImageProcessor::class, $this->sidecarLike());
        $this->assertSame(2560, ImageUploadPolicy::maxEdge(0), 'the sidecar decodes outside PHP');
        $this->assertSame(12_600_000, ImageUploadPolicy::whole()['pixels']);
    }

    public function test_the_browser_is_told_the_most_pixels_the_server_takes(): void
    {
        $this->app->instance(ImageProcessor::class, new GdImageProcessor);
        config(['openpne.images.max_source_pixels' => 3_000_000]);
        $this->assertSame(['most' => 3_000_000, 'row' => 1024], ImageUploadPolicy::pixels(PHP_INT_MAX));
        $this->assertSame(['most' => 2_000_000, 'row' => 1024], ImageUploadPolicy::pixels(2_000_000));
        $this->assertSame(['most' => 1024 * 1024, 'row' => 1024], ImageUploadPolicy::pixels(0), 'memory alone does not leave nothing to send');
        config(['openpne.images.max_source_pixels' => 1]);
        $this->assertSame(1024, ImageUploadPolicy::pixels(PHP_INT_MAX)['most']);

        // A raised upload cap does not count against a shrunk picture, which is far under it.
        config(['openpne.images.max_upload_kilobytes' => 20 * 1024]);
        $this->assertGreaterThan(2048 * 2048, ImageSourceLimit::heldPixels('128M', bundledGd: true, opcache: false, sourceBytes: ImageUploadPolicy::passthroughBytes()));

        config(['openpne.images.max_source_pixels' => 3_000_000]);
        $this->app->instance(ImageProcessor::class, $this->sidecarLike());
        $this->assertSame(['most' => 3_000_000, 'row' => 1], ImageUploadPolicy::pixels(0), 'the sidecar decodes outside PHP');
    }

    public function test_a_classic_form_renders_the_same_list(): void
    {
        $member = Member::factory()->create();
        $this->app->instance(ImageProcessor::class, $this->sidecarLike());

        $this->actingAs($member)->get('/member/avatar')->assertOk()->assertSee('accept="'.ImageIntake::imgproxy()->accept().'"', false);
    }

    public function test_a_classic_form_ships_the_same_thresholds_once_until_the_site_switches_them_off(): void
    {
        $member = Member::factory()->create();
        $this->app->instance(ImageProcessor::class, new GdImageProcessor);

        $page = (string) $this->actingAs($member)->get('/diary/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('#<script type="application/json" id="classic-image-shrink-policy">(.*?)</script>#s', $page, $policy));
        $this->assertSame(ImageUploadPolicy::shared(), json_decode($policy[1][0], true));
        // Two compose boxes on one page, as home renders them.
        $twice = Blade::render("@include('partials.classic-image-shrink')@include('partials.classic-image-shrink')@stack('scripts')");
        $this->assertSame(1, substr_count($twice, 'id="classic-image-shrink-policy"'));

        DB::table('sns_settings')->updateOrInsert(['key' => SnsSettingKey::ImageUploadBrowserShrink->value], ['value' => '0']);
        app(SnsSettingService::class)->clearCache();

        $this->actingAs($member)->get('/diary/new')->assertOk()->assertDontSee('classic-image-shrink', false);
    }

    private function sidecarLike(): ImageProcessor
    {
        return new class implements ImageProcessor
        {
            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                throw new \LogicException('not decoded here');
            }

            public function preservesAnimation(): bool
            {
                return true;
            }

            public function intake(): ImageIntake
            {
                return ImageIntake::imgproxy();
            }
        };
    }
}
