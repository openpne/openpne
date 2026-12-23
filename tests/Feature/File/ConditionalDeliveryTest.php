<?php

namespace Tests\Feature\File;

use App\Files\FileResponse;
use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\ImageCache;
use App\Files\ImageTransform;
use App\Models\File;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ImageBytes;
use Tests\TestCase;

class ConditionalDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('image_cache');
    }

    public function test_a_thumbnail_answers_a_matching_tag_with_304_and_no_bytes(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);
        $url = $file->thumbnailUrl(120, 120, square: true);

        $first = $this->actingAs($owner)->get($url);
        $first->assertOk();
        $etag = (string) $first->headers->get('ETag');
        $this->assertSame(ImageTransform::fromGeometry('w120_h120_sq')->etag($file->name, 'png'), $etag);
        $this->assertCacheControl($first, ['private' => true, 'max-age' => '31536000', 'immutable' => true]);

        // Nothing is read for a match: the tag is computed, not derived from the bytes.
        $this->mock(ImageCache::class)->shouldNotReceive('bytes');
        $again = $this->withHeader('If-None-Match', $etag)->get($url);
        $again->assertStatus(304);
        $this->assertSame('', $again->getContent());
        $this->assertSame($etag, $again->headers->get('ETag'));
        $this->assertCacheControl($again, ['private' => true, 'max-age' => '31536000', 'immutable' => true]);
        $this->forgetMock(ImageCache::class);

        $stale = $this->withHeader('If-None-Match', '"stale"')->get($url);
        $stale->assertOk();
        $this->assertNotSame('', $stale->getContent());
    }

    public function test_a_thumbnail_url_naming_no_encoder_or_another_one_is_kept_for_a_day(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);
        $bare = route('image.show', ['format' => 'png', 'geometry' => 'w120_h120_sq', 'name' => $file->name, 'ext' => 'png']);

        foreach ([$bare, $bare.'?v=', $bare.'?v=00000000', $bare.'?v[]='.ImageTransform::version()] as $url) {
            $response = $this->actingAs($owner)->get($url)->assertOk();
            $this->assertCacheControl($response, ['private' => true, 'max-age' => '86400']);
            $this->assertFalse($response->headers->hasCacheControlDirective('immutable'), $url);
        }
    }

    public function test_a_thumbnail_url_issued_under_another_encoder_is_no_longer_kept_for_good(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);
        $url = $file->thumbnailUrl(120, 120, square: true);

        config(['openpne.images.quality' => config('openpne.images.quality') - 1]);

        $response = $this->actingAs($owner)->get($url)->assertOk();
        $this->assertCacheControl($response, ['private' => true, 'max-age' => '86400']);
        $this->assertFalse($response->headers->hasCacheControlDirective('immutable'));
        $this->assertNotSame($url, $file->thumbnailUrl(120, 120, square: true));
    }

    public function test_the_thumbnail_tag_differs_by_geometry(): void
    {
        $owner = Member::factory()->create();
        $file = $this->avatar($owner);

        $square = $this->actingAs($owner)->get($file->thumbnailUrl(120, 120, square: true))->assertOk()->headers->get('ETag');
        $fit = $this->get($file->thumbnailUrl(120, 120))->assertOk()->headers->get('ETag');

        $this->assertNotSame($square, $fit);
    }

    public function test_an_original_answers_a_matching_tag_with_304_and_no_bytes(): void
    {
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner, ImageBytes::png());
        $url = route('file.show', $file->name);

        $first = $this->actingAs($owner)->get($url);
        $first->assertOk();
        $this->assertNotFalse(getimagesizefromstring($first->getContent()));
        $etag = (string) $first->headers->get('ETag');
        // The canonical's key, not the token: a new encoder makes every browser's copy stale with it.
        $this->assertSame(ImageTransform::raw()->etag($file->name, 'png'), $etag);
        $this->assertCacheControl($first, ['private' => true, 'max-age' => '0', 'must-revalidate' => true]);

        // The store is not opened for a match.
        $this->mock(FileStorage::class)->shouldNotReceive('readStream');
        $again = $this->withHeader('If-None-Match', $etag)->get($url);
        $again->assertStatus(304);
        $this->assertSame('', $again->getContent());
        $this->assertSame($etag, $again->headers->get('ETag'));
        $this->assertCacheControl($again, ['private' => true, 'max-age' => '0', 'must-revalidate' => true]);
        $this->forgetMock(FileStorage::class);

        $stale = $this->withHeader('If-None-Match', '"stale"')->get($url);
        $stale->assertOk();
        $this->assertNotFalse(getimagesizefromstring($stale->getContent()));
    }

    public function test_a_denied_viewer_holding_the_tag_is_answered_404_not_304(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $owner->blocksMade()->attach($viewer, ['created_at' => now()]);
        $thumbnail = $this->avatar($owner);
        $original = $this->memberImage($owner, ImageBytes::png());

        $this->actingAs($viewer)
            ->withHeader('If-None-Match', ImageTransform::fromGeometry('w120_h120_sq')->etag($thumbnail->name, 'png'))
            ->get($thumbnail->thumbnailUrl(120, 120, square: true))
            ->assertNotFound();

        $this->actingAs($viewer)
            ->withHeader('If-None-Match', ImageTransform::raw()->etag($original->name, 'png'))
            ->get(route('file.show', $original->name))
            ->assertNotFound();
    }

    public function test_the_admin_raw_route_answers_a_matching_tag_with_304_without_opening_the_store(): void
    {
        $file = $this->memberImage(Member::factory()->create(), 'PNGDATA');
        $url = route('admin.file.raw', ['file' => $file->getKey()]);
        $this->actingAsAdmin();

        $first = $this->get($url);
        $first->assertOk();
        $this->assertSame(FileResponse::etag($file), $first->headers->get('ETag'));

        $storage = $this->mock(FileStorage::class);
        $storage->shouldReceive('exists')->andReturn(true);
        $storage->shouldNotReceive('readStream');
        $again = $this->withHeader('If-None-Match', FileResponse::etag($file))->get($url);
        $again->assertStatus(304);
        $this->assertSame('', $again->getContent());
        $this->assertCacheControl($again, ['private' => true, 'max-age' => '0', 'must-revalidate' => true]);
        $this->forgetMock(FileStorage::class);

        $stale = $this->withHeader('If-None-Match', '"stale"')->get($url);
        $stale->assertOk();
        $this->assertSame('PNGDATA', $stale->streamedContent());
    }

    public function test_a_file_whose_bytes_are_gone_is_404_on_the_raw_route_even_with_the_tag(): void
    {
        // The existence check sits ahead of the 304 too: a row without bytes must not have a browser
        // keep drawing what the server no longer holds.
        $file = $this->memberImage(Member::factory()->create(), 'PNGDATA');
        $this->actingAsAdmin();
        $this->mock(FileStorage::class)->shouldReceive('exists')->andReturn(false);

        $this->withHeader('If-None-Match', FileResponse::etag($file))
            ->get(route('admin.file.raw', ['file' => $file->getKey()]))
            ->assertNotFound();
    }

    public function test_a_non_admin_holding_the_tag_is_refused_not_answered_304_on_the_raw_route(): void
    {
        // The route bypasses FilePolicy, so the administrator gate has to sit ahead of the 304: otherwise
        // a member with a token could tell an existing file (304) from a missing one.
        $file = $this->memberImage(Member::factory()->create(), 'PNGDATA');

        $this->withHeader('If-None-Match', FileResponse::etag($file))
            ->get(route('admin.file.raw', ['file' => $file->getKey()]))
            ->assertRedirect(route('login'));
        $this->actingAs(Member::factory()->create(), 'member')
            ->withHeader('If-None-Match', FileResponse::etag($file))
            ->get(route('admin.file.raw', ['file' => $file->getKey()]))
            ->assertForbidden();
    }

    /** @param  array<string, string|true>  $directives */
    private function assertCacheControl(TestResponse $response, array $directives): void
    {
        foreach ($directives as $directive => $value) {
            $this->assertTrue($response->headers->hasCacheControlDirective($directive), $directive);
            if ($value !== true) {
                $this->assertSame($value, $response->headers->getCacheControlDirective($directive), $directive);
            }
        }
    }

    private function avatar(Member $owner): File
    {
        return app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 240, 120), 'member', (int) $owner->getKey());
    }

    private function memberImage(Member $owner, string $bytes): File
    {
        $file = File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'member',
            'related_entity_id' => $owner->getKey(),
            'byte_size' => strlen($bytes),
        ]);

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return $file;
    }
}
