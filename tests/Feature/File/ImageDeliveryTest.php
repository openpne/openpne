<?php

namespace Tests\Feature\File;

use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\ImageCache;
use App\Files\ImageIntake;
use App\Files\ImageProcessor;
use App\Files\ImageSpec;
use App\Files\ImageTransform;
use App\Files\ProcessedImage;
use App\Models\File;
use App\Models\Member;
use App\Models\MemberImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Gif\Builder;
use Intervention\Gif\Decoder;
use Tests\TestCase;

class ImageDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('image_cache');
    }

    public function test_a_square_thumbnail_is_centre_cropped_to_the_exact_box(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner, 240, 120);

        $response = $this->actingAs($owner)->get($file->thumbnailUrl(120, 120, square: true));

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame([120, 120], $this->dimensions($response->getContent()));
    }

    public function test_a_crop_at_a_cell_ratio_fills_that_box_exactly(): void
    {
        // Modern asks for the grid cell's own ratio, so `_sq` has to cover a rectangle: the client
        // then scales that source with CSS cover instead of re-cropping it.
        $owner = Member::factory()->create();
        $file = $this->avatar($owner, 240, 120);

        $response = $this->actingAs($owner)->get($file->thumbnailUrl(300, 400, square: true));

        $response->assertOk();
        $this->assertSame([300, 400], $this->dimensions($response->getContent()));
    }

    public function test_a_fit_thumbnail_preserves_aspect_ratio_without_upscaling(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner, 240, 120);

        $response = $this->actingAs($owner)->get($file->thumbnailUrl(120, 120));

        $response->assertOk();
        $this->assertSame([120, 60], $this->dimensions($response->getContent()));
    }

    public function test_the_original_size_returns_the_source_dimensions(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner, 240, 120);

        $response = $this->actingAs($owner)->get($this->url($file, 'w_h'));

        $response->assertOk();
        $this->assertSame([240, 120], $this->dimensions($response->getContent()));
    }

    public function test_a_guest_gets_an_avatar_at_both_thumbnail_and_original_size(): void
    {
        // Both geometries are pinned: the thumbnail is what a page embeds, and w_h is the full-size
        // variant of the same URL.
        $file = $this->avatar(Member::factory()->create());

        $this->get($file->thumbnailUrl(120, 120, square: true))->assertOk();
        $this->get($this->url($file, 'w_h'))->assertOk();
    }

    public function test_a_guest_is_denied_a_thumbnail_the_policy_does_not_open(): void
    {
        $file = File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => null,
            'related_entity_id' => null,
        ]);

        $this->get($this->url($file, 'w120_h120_sq'))->assertNotFound();
    }

    public function test_a_blocked_member_gets_404(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $owner->blocksMade()->attach($viewer, ['created_at' => now()]);
        $file = $this->avatar($owner);

        $this->actingAs($viewer)->get($file->thumbnailUrl(120, 120, square: true))->assertNotFound();
    }

    public function test_a_non_whitelisted_size_is_rejected(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);

        $this->actingAs($owner)->get($this->url($file, 'w999_h999'))->assertNotFound();
    }

    /** OpenPNE 3 made any format out of any picture, so its links ask for a JPEG of a PNG. */
    public function test_a_format_that_is_not_the_files_own_is_sent_to_the_own_one(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner); // png

        $url = route('image.show', ['format' => 'jpg', 'geometry' => 'w120_h120', 'name' => $file->name, 'ext' => 'jpg']);
        $this->actingAs($owner)->get($url)->assertRedirect($this->url($file, 'w120_h120'));
        $this->actingAs($owner)->get(str_replace('w120_h120', 'w999_h999', $url))->assertNotFound();
        $this->actingAs($owner)->get(str_replace('w120_h120', 'w_h', $url))->assertRedirect($this->url($file, 'w_h'));

        // A picture the viewer may not see is not named by a redirect either.
        $file->forceFill(['related_entity_type' => 'nothing', 'related_entity_id' => null])->save();
        $this->actingAs(Member::factory()->create())->get($url)->assertNotFound();
    }

    public function test_a_variant_may_be_asked_for_as_webp_under_its_own_key_and_validator(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);

        $response = $this->actingAs($owner)->get($this->url($file, 'w120_h120_sq', 'webp'))->assertOk();

        $this->assertSame('image/webp', $response->headers->get('Content-Type'));
        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring((string) $response->getContent())[2]);
        $transform = ImageTransform::fromGeometry('w120_h120_sq');
        $this->assertSame($transform->etag($file->name, 'webp'), $response->headers->get('ETag'));
        $this->assertNotSame($transform->etag($file->name, 'png'), $response->headers->get('ETag'));
        Storage::disk('image_cache')->assertExists($transform->cacheKey($file->name, 'webp'));
        Storage::disk('image_cache')->assertMissing($transform->cacheKey($file->name, 'png'));
    }

    public function test_the_canonical_is_never_transcoded_and_the_two_halves_must_agree(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);

        $this->actingAs($owner)->get($this->url($file, 'w_h', 'webp'))->assertNotFound();
        $this->actingAs($owner)->get(route('image.show', ['format' => 'png', 'geometry' => 'w120_h120_sq', 'name' => $file->name, 'ext' => 'webp']))->assertNotFound();
    }

    public function test_a_processor_that_cannot_write_webp_answers_a_webp_url_with_nothing_remembered(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);
        $this->app->instance(ImageProcessor::class, new class($this->app->make(ImageProcessor::class)) implements ImageProcessor
        {
            public function __construct(private readonly ImageProcessor $inner) {}

            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                return $this->inner->process($bytes, $mime, $spec);
            }

            public function preservesAnimation(): bool
            {
                return $this->inner->preservesAnimation();
            }

            public function intake(): ImageIntake
            {
                return ImageIntake::gd(writesWebp: false);
            }
        });

        $this->actingAs($owner)->get($this->url($file, 'w120_h120_sq', 'webp'))->assertNotFound();

        Storage::disk('image_cache')->assertMissing(ImageTransform::fromGeometry('w120_h120_sq')->cacheKey($file->name, 'webp'));
        // The gate is on transcoding alone: a WebP file's own URL passes it whatever the intake says.
        $webp = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.webp', $this->webpBytes()), 'member', (int) $owner->getKey());
        $this->actingAs($owner)->get($this->url($webp, 'w120_h120_sq', 'webp'))->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    public function test_a_webp_url_is_gated_by_the_policy_before_its_validator(): void
    {
        $owner = Member::factory()->create();
        $stranger = Member::factory()->create();
        $file = $this->avatar($owner);
        $etag = ImageTransform::fromGeometry('w120_h120_sq')->etag($file->name, 'webp');
        $this->actingAs($owner)->get($this->url($file, 'w120_h120_sq', 'webp'))->assertOk();
        $owner->blocksMade()->attach($stranger, ['created_at' => now()]);

        $this->actingAs($stranger)->withHeader('If-None-Match', $etag)->get($this->url($file, 'w120_h120_sq', 'webp'))->assertNotFound();
    }

    public function test_the_thumbnail_is_cached_then_purged_when_the_file_is_deleted(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);
        $key = ImageTransform::fromGeometry('w120_h120_sq')->cacheKey($file->name, 'png');

        $this->actingAs($owner)->get($file->thumbnailUrl(120, 120, square: true))->assertOk();
        Storage::disk('image_cache')->assertExists($key);

        $file->delete();
        Storage::disk('image_cache')->assertMissing($key);
    }

    public function test_an_animated_gif_is_thumbnailed_to_a_single_still_frame(): void
    {
        $owner = Member::factory()->create();
        $file = $this->animatedGif($owner);

        $response = $this->actingAs($owner)->get($file->thumbnailUrl(120, 120));

        $response->assertOk();
        $this->assertSame(1, $this->frameCount($response->getContent()));
        // Not pinned to 120x120: GD reports a GIF at the size of its first frame's
        // descriptor rather than the logical screen, so the box it fits into is
        // driver-dependent — as it was in OpenPNE 3, which decoded the same way.
        $this->assertLessThanOrEqual([120, 120], $this->dimensions($response->getContent()));
    }

    public function test_the_original_size_keeps_its_frames_only_where_the_processor_does(): void
    {
        // The original is the canonical: one frame under GD, every frame under a processor that keeps them.
        $owner = Member::factory()->create();
        $file = $this->animatedGif($owner);

        $response = $this->actingAs($owner)->get($this->url($file, 'w_h', 'gif'));

        $response->assertOk();
        $this->assertSame(app(ImageProcessor::class)->preservesAnimation() ? 3 : 1, $this->frameCount($response->getContent()));
    }

    public function test_an_animated_variant_is_served_only_for_a_picture_recorded_as_animating(): void
    {
        // Recorded true under a processor that says so; under GD the variant is still one frame.
        $owner = Member::factory()->create();
        $this->processorReportsAnimation();
        $file = $this->animatedGif($owner);
        $this->assertTrue($file->animated);

        $response = $this->actingAs($owner)->get($file->thumbnailUrl(640, 640, animated: true));

        $response->assertOk();
        $this->assertSame(app(ImageProcessor::class)->preservesAnimation() ? 3 : 1, $this->frameCount($response->getContent()));
        // The `_a` in the URL reached the processor as the ask for frames.
        $this->assertSame([true], array_values(array_map(fn (ImageSpec $spec): bool => $spec->animated, array_filter($this->specsSeen, fn (ImageSpec $spec): bool => $spec->width === 640))));
        $this->assertThrows(fn () => $file->thumbnailUrl(640, 640, square: true, animated: true), \InvalidArgumentException::class);
        // Allowed as a still, not listed in animated_sizes: refused when built rather than a 404 URL.
        $this->assertThrows(fn () => $file->thumbnailUrl(120, 120, animated: true), \InvalidArgumentException::class);
        $this->assertNotSame($this->actingAs($owner)->get($file->thumbnailUrl(640, 640))->headers->get('ETag'), $response->headers->get('ETag'));
        $this->actingAs($owner)->get($this->url($file, 'w640_h640_sq_a', 'gif'))->assertNotFound();
        $this->actingAs($owner)->get($this->url($file, 'w_h_a', 'gif'))->assertNotFound();
    }

    public function test_an_animated_variant_is_not_found_for_a_picture_not_known_to_animate(): void
    {
        // A still under either processor, and a picture nothing has recorded yet.
        $owner = Member::factory()->create();
        $still = app(FileUploader::class)->store(UploadedFile::fake()->image('s.png', 16, 16), 'member', (int) $owner->getKey());
        $this->assertFalse($still->animated);
        $unknown = $this->animatedGif($owner);
        $unknown->update(['animated' => null]);

        $this->actingAs($owner)->get($still->thumbnailUrl(640, 640, animated: true))->assertNotFound();
        $this->actingAs($owner)->get($unknown->thumbnailUrl(640, 640, animated: true))->assertNotFound();
        // Not a 304 either: the gate sits before the validator.
        $this->actingAs($owner)->get($still->thumbnailUrl(640, 640, animated: true), ['If-None-Match' => ImageTransform::fromGeometry('w640_h640_a')?->etag($still->name, 'png')])->assertNotFound();
        $this->actingAs($owner)->get($still->thumbnailUrl(640, 640))->assertOk();
    }

    public function test_a_source_the_processor_refuses_is_not_found(): void
    {
        // Stored before the limit moved, as an OpenPNE 3 row or a tightened setting leaves it: a
        // deterministic refusal is the picture not being there, not a server error.
        $owner = Member::factory()->create();
        $file = $this->avatar($owner, 240, 120);
        $this->actingAs($owner)->get($file->thumbnailUrl(120, 120))->assertOk();

        Storage::fake('image_cache');
        config(['openpne.images.max_source_pixels' => 100 * 100]);

        $this->actingAs($owner)->get($file->thumbnailUrl(120, 120))->assertNotFound();
    }

    public function test_a_variant_cached_by_an_earlier_generation_is_not_served(): void
    {
        // The cache disk outlives a release, and a variant is only regenerated on a miss, so a
        // thumbnail cached before a change to the pipeline would otherwise be served forever.
        $owner = Member::factory()->create();
        $file = $this->animatedGif($owner);
        Storage::disk('image_cache')->put("{$file->name}/w120_h120.gif", 'stale bytes');

        $response = $this->actingAs($owner)->get($file->thumbnailUrl(120, 120));

        $response->assertOk();
        $this->assertNotSame('stale bytes', $response->getContent());
        $this->assertSame(1, $this->frameCount($response->getContent()));
    }

    public function test_migrated_openpne3_names_with_underscores_or_dots_are_served(): void
    {
        // A migrated file keeps its OpenPNE 3 name verbatim, and OpenPNE 3 allowed [\w._-], so an
        // underscore and a dot both have to route.
        $owner = Member::factory()->create();

        foreach (['m_42_abcdef_jpg', 'test1.jpg'] as $name) {
            $file = $this->imageFileNamed($owner, $name);

            $this->actingAs($owner)->get($file->thumbnailUrl(120, 120, square: true))
                ->assertOk();
        }
    }

    private function imageFileNamed(Member $owner, string $name): File
    {
        $file = File::factory()->create([
            'name' => $name,
            'type' => 'image/jpeg',
            'related_entity_type' => 'member',
            'related_entity_id' => $owner->getKey(),
        ]);

        $upload = UploadedFile::fake()->image('a.jpg', 240, 120);
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, (string) file_get_contents($upload->getRealPath()));
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return $file;
    }

    private function avatar(Member $owner, int $width = 240, int $height = 120): File
    {
        $file = app(FileUploader::class)->store(
            UploadedFile::fake()->image('a.png', $width, $height),
            'member',
            (int) $owner->getKey(),
        );
        MemberImage::query()->create(['member_id' => $owner->getKey(), 'file_id' => $file->getKey()]);

        return $file;
    }

    private function webpBytes(): string
    {
        $gd = imagecreatetruecolor(20, 20);
        ob_start();
        imagewebp($gd);

        return (string) ob_get_clean();
    }

    private function url(File $file, string $geometry, string $format = 'png'): string
    {
        return route('image.show', ['format' => $format, 'geometry' => $geometry, 'name' => $file->name, 'ext' => $format]);
    }

    /**
     * A three-frame GIF whose first frame is smaller than the logical screen, as an
     * optimised GIF's is: the frames after it are deltas placed at an offset, which is
     * what a thumbnail must not try to compose.
     */
    private function animatedGif(Member $owner): File
    {
        $builder = Builder::canvas(400, 400);
        $builder->addFrame(source: self::gifFrame(320, 10), delay: 0.1, left: 40, top: 40);
        $builder->addFrame(source: self::gifFrame(60, 120), delay: 0.1, left: 200, top: 300);
        $builder->addFrame(source: self::gifFrame(60, 240), delay: 0.1, left: 210, top: 300);
        $builder->setLoops(0);

        return app(FileUploader::class)->store(
            UploadedFile::fake()->createWithContent('a.gif', $builder->encode()),
            'member',
            (int) $owner->getKey(),
        );
    }

    /** @var list<ImageSpec> */
    public array $specsSeen = [];

    /** GD's answer with the flag flipped: enough to record `animated` true without a sidecar. */
    private function processorReportsAnimation(): void
    {
        $inner = $this->app->make(ImageProcessor::class);
        $test = $this;
        $this->app->instance(ImageProcessor::class, new class($inner, $test) implements ImageProcessor
        {
            public function __construct(private readonly ImageProcessor $inner, private readonly ImageDeliveryTest $test) {}

            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                $this->test->specsSeen[] = $spec;
                $processed = $this->inner->process($bytes, $mime, $spec);

                return new ProcessedImage($processed->bytes, $processed->mime, $processed->width, $processed->height, $spec->isCanonical() ? $mime === 'image/gif' : $processed->animated);
            }

            public function preservesAnimation(): bool
            {
                return $this->inner->preservesAnimation();
            }

            public function intake(): ImageIntake
            {
                return $this->inner->intake();
            }
        });
        $this->app->forgetInstance(ImageCache::class);
        $this->app->forgetInstance(FileUploader::class);
    }

    /** One frame as a standalone GIF, the form Builder::addFrame() takes. */
    private static function gifFrame(int $side, int $shade): string
    {
        $gd = imagecreate($side, $side);
        imagecolorallocate($gd, $shade, 40, 200);

        ob_start();
        imagegif($gd);

        return (string) ob_get_clean();
    }

    private function frameCount(string $bytes): int
    {
        return count(Decoder::decode($bytes)->frames());
    }

    /** @return array{0: int, 1: int} */
    private function dimensions(string $bytes): array
    {
        $size = getimagesizefromstring($bytes);

        return [$size[0], $size[1]];
    }
}
