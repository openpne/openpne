<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Files\AnimationProbe;
use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\GdImageProcessor;
use App\Files\ImageCache;
use App\Files\ImageIntake;
use App\Files\ImageProcessor;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageSpec;
use App\Files\ImageTransform;
use App\Files\ProcessedImage;
use App\Models\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Gif\Builder;
use Mockery;
use Tests\Support\FrameKeepingProcessor;
use Tests\Support\ImageBytes;
use Tests\TestCase;

class ImageCacheCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_counts_warm_cold_refused_and_unshown_pictures_and_names_the_last_two(): void
    {
        $warm = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 8, 8));
        $cold = $this->stored('image/png', ImageBytes::png());
        $refused = $this->stored('image/png', 'not an image at all');
        // A type nothing here shows as a picture (OpenPNE 3's API upload wrote any type) must at least be listed.
        $unshown = $this->stored('image/bmp', ImageBytes::png());
        $this->stored('application/pdf', '%PDF-1.4');
        $this->assertThrows(fn () => app(ImageCache::class)->canonical($refused));

        $this->artisan('openpne:image-cache', ['action' => 'status'])
            ->expectsOutputToContain('Pictures: 4')
            ->expectsOutputToContain('canonical: 1')
            ->expectsOutputToContain('cold:      1')
            ->expectsOutputToContain('refused:   1')
            ->expectsOutputToContain('unshown:   1')
            ->expectsOutputToContain('animated:  0')
            ->expectsOutputToContain('unknown:   2')
            ->expectsOutputToContain("#{$refused->id} {$refused->name}: ")
            ->expectsOutputToContain("#{$unshown->id} {$unshown->name}: image/bmp")
            ->assertSuccessful();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($warm));
        $this->assertFalse(app(ImageCache::class)->hasCanonical($cold));
    }

    public function test_warm_generates_the_canonical_and_records_the_size_of_cold_pictures(): void
    {
        $cold = $this->stored('image/png', ImageBytes::png(64, 32));
        $sizeless = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 8, 8));
        $sizeless->update(['width' => null, 'height' => null]);
        $unshown = $this->stored('image/tiff', ImageBytes::png());

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 2.')
            ->expectsOutputToContain('unshown:     1')
            ->expectsOutputToContain("#{$unshown->id} {$unshown->name}: image/tiff")
            ->assertSuccessful();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($cold));
        $this->assertSame([64, 32], [$cold->refresh()->width, $cold->height]);
        $this->assertSame([8, 8], [$sizeless->refresh()->width, $sizeless->height]);
    }

    public function test_warm_goes_newest_first_and_a_limit_counts_only_the_pictures_it_makes(): void
    {
        $older = $this->stored('image/png', ImageBytes::png());
        $newer = $this->stored('image/png', ImageBytes::png());
        // The newest row is warm already and the one before it has no bytes: neither spends the limit.
        $gone = File::factory()->create(['type' => 'image/png']);
        $warm = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 8, 8));

        $this->artisan('openpne:image-cache', ['action' => 'warm', '--limit' => '1'])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 1. Stopped at --limit 1; the next run goes on from there.')
            ->expectsOutputToContain('unreadable:  1')
            ->assertFailed();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($newer));
        $this->assertTrue(app(ImageCache::class)->hasCanonical($warm));
        $this->assertFalse(app(ImageCache::class)->hasCanonical($older));
        $this->assertFalse(app(ImageCache::class)->hasCanonical($gone));

        $this->artisan('openpne:image-cache', ['action' => 'warm', '--limit' => '1'])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 1.')
            ->doesntExpectOutputToContain('Stopped at --limit')
            ->assertFailed();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($older));
    }

    public function test_warm_since_a_date_leaves_the_pictures_stored_before_it_cold(): void
    {
        $before = $this->stored('image/png', ImageBytes::png());
        $before->forceFill(['created_at' => '2015-06-01 00:00:00'])->save();
        $onTheDay = $this->stored('image/png', ImageBytes::png());
        $onTheDay->forceFill(['created_at' => '2020-01-01 00:00:00'])->save();

        $this->artisan('openpne:image-cache', ['action' => 'warm', '--since' => '2020-01-01'])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 1.')
            ->assertSuccessful();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($onTheDay));
        $this->assertFalse(app(ImageCache::class)->hasCanonical($before));
    }

    public function test_a_limit_that_is_not_a_count_or_a_since_that_is_not_a_date_is_refused(): void
    {
        $cold = $this->stored('image/png', ImageBytes::png());

        $this->artisan('openpne:image-cache', ['action' => 'warm', '--limit' => '0'])
            ->expectsOutputToContain('--limit [0] is not a positive count.')
            ->assertFailed();
        $this->artisan('openpne:image-cache', ['action' => 'rebuild', '--limit' => '1'])
            ->expectsOutputToContain('--limit is for warm only:')
            ->assertFailed();
        $this->artisan('openpne:image-cache', ['action' => 'rebuild', '--since' => 'yesterday-ish'])
            ->expectsOutputToContain('--since [yesterday-ish] is not a date.')
            ->assertFailed();
        $this->artisan('openpne:image-cache', ['action' => 'warm', '--since' => ''])
            ->expectsOutputToContain('--since [] is not a date.')
            ->assertFailed();

        $this->assertFalse(app(ImageCache::class)->hasCanonical($cold));
    }

    public function test_status_counts_within_the_since_slice(): void
    {
        $before = $this->stored('image/png', ImageBytes::png());
        $before->forceFill(['created_at' => '2015-06-01 00:00:00'])->save();
        $this->stored('image/png', ImageBytes::png());

        $this->artisan('openpne:image-cache', ['action' => 'status', '--since' => '2020-01-01'])
            ->expectsOutputToContain('Pictures: 1')
            ->assertSuccessful();
    }

    public function test_warm_remembers_a_refusal_and_skips_it_until_asked_to_retry(): void
    {
        // Refused under a tight pixel cap (both processors apply it), then accepted once it is raised and retried.
        $file = $this->stored('image/png', ImageBytes::png(64, 32));
        config(['openpne.images.max_source_pixels' => 16 * 16]);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 0 picture(s), recorded facts for 0.')
            ->expectsOutputToContain('refused:     1')
            ->assertSuccessful();
        $this->assertNotNull(app(ImageCache::class)->refusal($file));

        config(['openpne.images.max_source_pixels' => 0]);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('skipped:     1')
            ->assertSuccessful();
        $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
        // The favicon verdict drawn from the refusal (App\Files\AppIcon) goes with it.
        $icon = ImageTransform::encoderPrefix($file->name).'/app-icon-32.refused';
        Storage::disk('image_cache')->put($icon, '');

        $this->artisan('openpne:image-cache', ['action' => 'warm', '--retry-failed' => true])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 1.')
            ->assertSuccessful();
        $this->assertTrue(app(ImageCache::class)->hasCanonical($file));
        $this->assertNull(app(ImageCache::class)->refusal($file));
        Storage::disk('image_cache')->assertMissing($icon);
    }

    public function test_warm_rewrites_the_size_of_a_picture_it_makes_a_canonical_for(): void
    {
        // A size recorded under another encoder (ext-exif arriving, say) is a different picture's.
        $file = $this->stored('image/png', ImageBytes::png(64, 32));
        $file->update(['width' => 10, 'height' => 5]);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 1.')
            ->assertSuccessful();

        $this->assertSame([64, 32], [$file->refresh()->width, $file->height]);
    }

    public function test_a_retry_during_an_outage_keeps_the_remembered_reason(): void
    {
        $file = $this->stored('image/png', 'not an image at all');
        $this->assertThrows(fn () => app(ImageCache::class)->canonical($file));
        $reason = app(ImageCache::class)->refusal($file);
        $this->processorIsDown();

        $this->artisan('openpne:image-cache', ['action' => 'warm', '--retry-failed' => true])
            ->expectsOutputToContain('unavailable: 1')
            ->assertFailed();

        $this->assertSame($reason, app(ImageCache::class)->refusal($file));
    }

    public function test_warm_fills_a_missing_animated_fact_from_the_canonical_and_leaves_what_it_cannot_judge(): void
    {
        // Both have a canonical on the disk; one the probe reads, one cut short so it cannot.
        $known = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 8, 8));
        $known->update(['animated' => null]);
        $unjudged = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('b.gif', $this->animatedGif()));
        $unjudged->update(['animated' => null]);
        Storage::disk('image_cache')->put(ImageTransform::raw()->cacheKey($unjudged->name, 'gif'), substr($this->animatedGif(), 0, 40));
        $this->underAFrameKeepingProcessor();

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 0 picture(s), recorded facts for 1.')
            ->assertSuccessful();

        $this->assertFalse($known->refresh()->animated);
        $this->assertNull($unjudged->refresh()->animated);
    }

    public function test_a_gif_over_the_walk_bound_stays_unknown_and_its_canonical_is_not_read(): void
    {
        // Configured in kilobytes; the canonical on the disk is over it, so its bytes are never fetched.
        config(['openpne.images.max_gif_walk_kilobytes' => 1]);
        $file = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.gif', $this->animatedGif()));
        $file->update(['animated' => null]);
        Storage::disk('image_cache')->put(ImageTransform::raw()->cacheKey($file->name, 'gif'), str_pad($this->animatedGif(), 2048, "\0"));
        $this->underAFrameKeepingProcessor();
        $cache = Mockery::mock(app(ImageCache::class))->makePartial();
        $cache->shouldNotReceive('canonical');
        $this->app->instance(ImageCache::class, $cache);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 0 picture(s), recorded facts for 0.')
            ->assertSuccessful();
        $this->assertNull($file->refresh()->animated);

        $this->app->forgetInstance(ImageCache::class);
        config(['openpne.images.max_gif_walk_kilobytes' => 0]);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 0 picture(s), recorded facts for 1.')
            ->assertSuccessful();
        $this->assertTrue($file->refresh()->animated);
    }

    public function test_warm_reads_an_animated_webp_flag_from_its_canonical(): void
    {
        // The extended header's animation bit, at byte 20, is the whole answer for a WebP.
        $webp = $this->webp("\x02".str_repeat("\x00", 9));
        $file = $this->stored('image/webp', $webp);
        $file->update(['width' => 8, 'height' => 8]);
        Storage::disk('image_cache')->put(ImageTransform::raw()->cacheKey($file->name, 'webp'), $webp);
        $this->underAFrameKeepingProcessor();

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 0 picture(s), recorded facts for 1.')
            ->assertSuccessful();

        $this->assertTrue($file->refresh()->animated);
    }

    public function test_a_processor_that_cannot_tell_leaves_the_recorded_fact_alone(): void
    {
        $file = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.gif', $this->animatedGif()));
        $file->update(['animated' => true]);
        $inner = $this->app->make(ImageProcessor::class);
        $this->app->instance(ImageProcessor::class, new class($inner) implements ImageProcessor
        {
            public function __construct(private readonly ImageProcessor $inner) {}

            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                $processed = $this->inner->process($bytes, $mime, $spec);

                return new ProcessedImage($processed->bytes, $processed->mime, $processed->width, $processed->height, null);
            }

            public function preservesAnimation(): bool
            {
                return true;
            }

            public function intake(): ImageIntake
            {
                return ImageIntake::gd();
            }
        });
        $this->app->forgetInstance(ImageCache::class);

        $this->artisan('openpne:image-cache', ['action' => 'rebuild'])
            ->expectsOutputToContain('Rebuilt 1 picture(s), recorded facts for 0.')
            ->assertSuccessful();

        $this->assertTrue($file->refresh()->animated);
    }

    public function test_rebuild_rewrites_the_animated_fact_when_the_processor_disagrees_with_the_row(): void
    {
        // Same size, another verdict: the guard that skips an unchanged size must not skip this.
        $file = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 8, 8));
        $file->update(['animated' => true]);

        $this->artisan('openpne:image-cache', ['action' => 'rebuild'])
            ->expectsOutputToContain('Rebuilt 1 picture(s), recorded facts for 1.')
            ->assertSuccessful();

        $this->assertFalse($file->refresh()->animated);
    }

    public function test_a_picture_viewed_after_a_switch_to_a_frame_keeping_processor_is_recorded_by_the_next_warm(): void
    {
        // Uploaded under GD, then viewed once under the sidecar before the operator warms: the view makes the canonical.
        $this->useProcessor('gd', new GdImageProcessor);
        $file = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.gif', $this->animatedGif()));
        $this->useProcessor('imgproxy', $this->keepingFrames());
        app(ImageCache::class)->canonical($file);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])->assertSuccessful();

        $this->assertTrue($file->refresh()->animated);
    }

    public function test_under_gd_warm_leaves_a_gif_unjudged_without_reading_its_canonical(): void
    {
        $this->useProcessor('gd', new GdImageProcessor);
        $file = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.gif', $this->animatedGif()));
        $this->assertNull($file->animated);
        $cache = Mockery::mock(app(ImageCache::class))->makePartial();
        $cache->shouldNotReceive('canonical');
        $this->app->instance(ImageCache::class, $cache);

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 0 picture(s), recorded facts for 0.')
            ->assertSuccessful();

        $this->assertNull($file->refresh()->animated);
    }

    public function test_a_gd_rebuild_keeps_the_fact_a_frame_keeping_processor_recorded(): void
    {
        $this->useProcessor('gd', new GdImageProcessor);
        $file = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.gif', $this->animatedGif()));
        $file->update(['animated' => true]);

        $this->artisan('openpne:image-cache', ['action' => 'rebuild'])
            ->expectsOutputToContain('Rebuilt 1 picture(s), recorded facts for 0.')
            ->assertSuccessful();

        $this->assertTrue($file->refresh()->animated);
    }

    public function test_rebuild_discards_every_derived_file_and_makes_the_canonical_again(): void
    {
        $file = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 64, 32));
        $variant = ImageTransform::fromGeometry('w120_h120')->cacheKey($file->name, 'png');
        app(ImageCache::class)->bytes($file, ImageTransform::fromGeometry('w120_h120'), 'png');
        Storage::disk('image_cache')->assertExists($variant);
        Storage::disk('image_cache')->put(ImageTransform::raw()->cacheKey($file->name, 'png'), 'STALE');
        // A quality change moves the encoder directory; the old one is only ever reclaimed here.
        Storage::disk('image_cache')->put("{$file->name}/g3/gd-q60/w_h.png", 'OLD ENCODER');
        // A size recorded under another encoder (ext-exif arriving, say) is a different picture's.
        $file->update(['width' => 10, 'height' => 5]);

        $this->artisan('openpne:image-cache', ['action' => 'rebuild'])
            ->expectsOutputToContain('Rebuilt 1 picture(s), recorded facts for 1.')
            ->assertSuccessful();

        Storage::disk('image_cache')->assertMissing($variant);
        Storage::disk('image_cache')->assertMissing("{$file->name}/g3/gd-q60/w_h.png");
        $this->assertNotSame('STALE', Storage::disk('image_cache')->get(ImageTransform::raw()->cacheKey($file->name, 'png')));
        $this->assertSame([64, 32], array_slice((array) getimagesizefromstring(app(ImageCache::class)->canonical($file)), 0, 2));
        $this->assertSame([64, 32], [$file->refresh()->width, $file->height]);
    }

    public function test_rebuild_keeps_what_it_has_when_the_bytes_cannot_be_read_or_the_processor_is_down(): void
    {
        $gone = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 8, 8));
        $variant = ImageTransform::fromGeometry('w120_h120')->cacheKey($gone->name, 'png');
        app(ImageCache::class)->bytes($gone, ImageTransform::fromGeometry('w120_h120'), 'png');
        app(FileStorage::class)->delete($gone);

        $this->artisan('openpne:image-cache', ['action' => 'rebuild'])
            ->expectsOutputToContain('unreadable:  1')
            ->expectsOutputToContain("#{$gone->id} {$gone->name}: ")
            ->assertFailed();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($gone));
        Storage::disk('image_cache')->assertExists($variant);

        $sound = app(FileUploader::class)->store(UploadedFile::fake()->image('b.png', 8, 8));
        $this->processorIsDown();

        $this->artisan('openpne:image-cache', ['action' => 'rebuild'])
            ->expectsOutputToContain('unavailable: 1')
            ->assertFailed();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($sound));
    }

    public function test_a_processor_outage_is_counted_and_fails_the_run_without_a_marker(): void
    {
        $file = $this->stored('image/png', ImageBytes::png());
        $this->processorIsDown();

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('unavailable: 1')
            ->doesntExpectOutputToContain('the run stopped')
            ->assertFailed();

        $this->assertNull(app(ImageCache::class)->refusal($file));
    }

    public function test_an_outage_ends_the_run_after_three_pictures_in_a_row(): void
    {
        foreach (range(1, 5) as $_) {
            $this->stored('image/png', ImageBytes::png());
        }
        $this->processorIsDown();

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('unavailable: 3')
            ->expectsOutputToContain('the run stopped after 3 failures in a row')
            ->assertFailed();
    }

    public function test_a_row_whose_bytes_are_gone_fails_the_run_and_the_run_goes_on(): void
    {
        $missing = File::factory()->create(['type' => 'image/png']);
        $good = $this->stored('image/png', ImageBytes::png());

        $this->artisan('openpne:image-cache', ['action' => 'warm'])
            ->expectsOutputToContain('Warmed 1 picture(s), recorded facts for 1.')
            ->expectsOutputToContain('unreadable:  1')
            ->expectsOutputToContain("#{$missing->id} {$missing->name}: ")
            ->assertFailed();

        $this->assertTrue(app(ImageCache::class)->hasCanonical($good));
    }

    public function test_a_cache_disk_that_refuses_the_write_fails_the_run(): void
    {
        $this->skipUnlessModeBitsBind();

        // Four cold pictures but three refusals counted: the run stops rather than discard any more.
        $file = $this->stored('image/png', ImageBytes::png());
        foreach (range(1, 3) as $more) {
            $this->stored('image/png', ImageBytes::png());
        }
        $root = Storage::disk('image_cache')->path('');
        chmod($root, 0o500);

        try {
            $this->artisan('openpne:image-cache', ['action' => 'warm'])
                ->expectsOutputToContain('Warmed 0 picture(s)')
                ->expectsOutputToContain('unwritten:   3  (the cache disk refused the write)')
                ->expectsOutputToContain('the run stopped after 3 failures in a row')
                ->assertFailed();
        } finally {
            chmod($root, 0o755);
        }

        $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
    }

    public function test_an_unknown_action_is_refused(): void
    {
        $this->artisan('openpne:image-cache', ['action' => 'purge'])->assertFailed();
    }

    public function test_the_old_backfill_name_still_warms(): void
    {
        $cold = $this->stored('image/png', ImageBytes::png(16, 8));

        $this->artisan('openpne:backfill-image-dimensions')->assertSuccessful();

        $this->assertSame([16, 8], [$cold->refresh()->width, $cold->height]);
    }

    /** A RIFF/WEBP whose first chunk is the extended header with the given flags byte. */
    private function webp(string $vp8x): string
    {
        $chunk = 'VP8X'.pack('V', strlen($vp8x)).$vp8x;

        return 'RIFF'.pack('V', 4 + strlen($chunk)).'WEBP'.$chunk;
    }

    /** Three frames of one shade each on an 8x8 screen. */
    private function animatedGif(): string
    {
        $builder = Builder::canvas(8, 8);

        foreach ([40, 140, 240] as $shade) {
            $gd = imagecreate(8, 8);
            imagecolorallocate($gd, $shade, 40, 200);
            ob_start();
            imagegif($gd);
            $builder->addFrame(source: (string) ob_get_clean(), delay: 0.1);
        }

        return $builder->encode();
    }

    private function useProcessor(string $name, ImageProcessor $processor): void
    {
        config(['openpne.images.processor' => $name]);
        $this->app->instance(ImageProcessor::class, $processor);
        $this->app->forgetInstance(ImageCache::class);
    }

    /** The configured processor name stays, so the canonicals already on the disk are the ones read. */
    private function underAFrameKeepingProcessor(): void
    {
        $this->app->instance(ImageProcessor::class, new FrameKeepingProcessor);
        $this->app->forgetInstance(ImageCache::class);
    }

    /** Stands in for the sidecar: the source is its own canonical, judged by the probe as the sidecar's answer is. */
    private function keepingFrames(): ImageProcessor
    {
        return new class implements ImageProcessor
        {
            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                $size = (array) getimagesizefromstring($bytes);
                $type = ImageSpec::mimeFor($spec->format);

                return new ProcessedImage($bytes, $type, (int) $size[0], (int) $size[1], AnimationProbe::of($bytes, $type));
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

    private function processorIsDown(): void
    {
        $this->app->instance(ImageProcessor::class, new class implements ImageProcessor
        {
            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                throw new ImageProcessorUnavailableException('imgproxy did not answer');
            }

            public function preservesAnimation(): bool
            {
                return false;
            }

            public function intake(): ImageIntake
            {
                return ImageIntake::gd();
            }
        });
        $this->app->forgetInstance(ImageCache::class);
    }

    public function test_prune_deletes_what_no_view_reads_again_and_nothing_else(): void
    {
        $file = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 700, 700));
        $legacy = File::factory()->create(['type' => 'image/png', 'name' => 'm_1_abc/x.png']);
        $disk = Storage::disk('image_cache');
        $canonical = ImageTransform::raw()->cacheKey($file->name, 'png');
        $current = dirname($canonical);
        $generation = dirname($current);
        $sibling = str_ends_with($current, '-noexif') ? substr($current, 0, -7) : "{$current}-noexif";
        $kept = [$canonical, "{$current}/w320_h320.webp", "{$sibling}/w320_h320.webp", "{$current}/.tmp-now"];
        $gone = ["{$file->name}/g1/gd-q75/w_h.png", "{$file->name}/g1/gd-q75/w320_h320.png", "{$generation}/other-q85/w_h.failed", ImageTransform::directory($legacy->name).'/g1/gd-q75/w_h.png', "{$current}/.tmp-old"];
        foreach (array_diff([...$kept, ...$gone], [$canonical]) as $path) {
            $disk->put($path, 'x');
        }
        touch($disk->path("{$current}/.tmp-old"), now()->subDays(2)->getTimestamp());
        touch($disk->path($canonical), now()->subYear()->getTimestamp());

        $this->artisan('openpne:image-cache', ['action' => 'prune', '--dry-run' => true])->expectsOutputToContain('Would prune 5 file(s), 0.0 MB.')->assertSuccessful();
        $disk->assertExists([...$kept, ...$gone]);

        $this->artisan('openpne:image-cache', ['action' => 'prune'])->expectsOutputToContain('Pruned 5 file(s), 0.0 MB.')->assertSuccessful();
        $disk->assertExists($kept);
        $disk->assertMissing([...$gone, "{$file->name}/g1", "{$generation}/other-q85", ImageTransform::directory($legacy->name).'/g1']);
    }

    public function test_prune_by_age_takes_the_canonical_alone_and_the_next_view_makes_it_again(): void
    {
        $file = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 700, 700));
        $young = app(FileUploader::class)->store(UploadedFile::fake()->image('b.png', 8, 8));
        $lost = app(FileUploader::class)->store(UploadedFile::fake()->image('c.png', 8, 8));
        $refused = $this->stored('image/png', 'not an image at all');
        $cache = app(ImageCache::class);
        $variant = ImageTransform::fromGeometry('w320_h320');
        $cache->bytes($file, $variant, 'webp');
        $this->assertThrows(fn () => $cache->canonical($refused));
        // The stored bytes of this one are gone, so its canonical is all there is.
        app(FileStorage::class)->delete($lost);
        $disk = Storage::disk('image_cache');
        foreach ([$file, $lost, $refused] as $old) {
            foreach ($disk->allFiles(ImageTransform::directory($old->name)) as $path) {
                touch($disk->path($path), now()->subDays(31)->getTimestamp());
            }
        }

        $this->artisan('openpne:image-cache', ['action' => 'prune'])->expectsOutputToContain('Pruned 0 file(s)')->assertSuccessful();
        $this->artisan('openpne:image-cache', ['action' => 'prune', '--days' => '32'])->expectsOutputToContain('Pruned 0 file(s)')->assertSuccessful();
        $this->artisan('openpne:image-cache', ['action' => 'prune', '--days' => '30'])->expectsOutputToContain('Pruned 1 file(s)')->assertSuccessful();

        $this->assertSame([false, true, true], [$cache->hasCanonical($file), $cache->hasCanonical($young), $cache->hasCanonical($lost)]);
        $this->assertNotNull($cache->refusal($refused));
        $disk->assertExists($variant->cacheKey($file->name, 'webp'));

        $this->assertNotSame('', $cache->canonical($file));
        $this->artisan('openpne:image-cache', ['action' => 'prune', '--days' => '30'])->expectsOutputToContain('Pruned 0 file(s)')->assertSuccessful();
    }

    public function test_prune_refuses_days_that_are_not_a_count(): void
    {
        foreach (['0', '-1', 'x', '', null, '36501', '1000000000000000', '99999999999999999999'] as $days) {
            $this->artisan('openpne:image-cache', ['action' => 'prune', '--days' => $days])->expectsOutputToContain('is not a number of days from 1 to 36500')->assertFailed();
        }
    }

    public function test_the_options_of_prune_are_refused_with_any_other_action(): void
    {
        $file = $this->stored('image/png', ImageBytes::png());

        foreach (['status', 'warm', 'rebuild'] as $action) {
            foreach (['--dry-run' => true, '--days' => '30'] as $option => $value) {
                $this->artisan('openpne:image-cache', ['action' => $action, $option => $value])->expectsOutputToContain('for prune only')->assertFailed();
            }
        }
        $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
    }

    private function stored(string $type, string $bytes): File
    {
        $file = File::factory()->create(['type' => $type, 'byte_size' => strlen($bytes)]);

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return $file;
    }
}
