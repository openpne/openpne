<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Features\AdminOperations\AdminOperationType;
use App\Features\Banner\Actions\StoreBannerImage;
use App\Files\ImageProcessingException;
use App\Models\AdminOperation;
use App\Models\Banner;
use App\Models\BannerImage;
use App\Models\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BannerImagesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/banner-images';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_an_image_is_added_changed_and_deleted_with_its_file(): void
    {
        $this->get(self::URL.'/create')->assertOk();
        $this->post(self::URL, ['image' => UploadedFile::fake()->image('a.png', 60, 20), 'url' => '/groups/1', 'name' => 'Promo'])
            ->assertSessionHasNoErrors()->assertRedirect(self::URL);
        $image = BannerImage::query()->sole();
        $first = $image->file;
        $this->assertSame(['/groups/1', 'Promo'], [$image->url, $image->name]);

        // Only what was changed is sent, and the file stays.
        $this->post(self::URL."/{$image->id}", ['name' => null])->assertSessionHasNoErrors();
        $this->assertSame(['/groups/1', null, $first->id], [$image->refresh()->url, $image->name, $image->file_id]);

        $this->post(self::URL."/{$image->id}", ['image' => UploadedFile::fake()->image('b.png', 80, 20)])->assertSessionHasNoErrors();
        $this->assertNotSame($first->id, $image->refresh()->file_id);
        $this->assertModelMissing($first);

        $this->delete(self::URL."/{$image->id}")->assertRedirect(self::URL);
        $this->assertSame([0, 0], [BannerImage::query()->count(), File::query()->count()]);
        $this->assertSame(
            [AdminOperationType::ItemCreated, AdminOperationType::ItemUpdated, AdminOperationType::ItemUpdated, AdminOperationType::ItemDeleted],
            AdminOperation::query()->orderBy('id')->pluck('operation')->all(),
        );
    }

    public function test_the_list_shows_the_picture_its_size_and_where_it_stands(): void
    {
        $image = BannerImage::factory()->create(['name' => null, 'url' => 'https://ad.example.test']);
        $image->file->update(['width' => 60, 'height' => 20]);
        Banner::create(['name' => 'top_after'])->images()->attach($image);

        $this->get(self::URL)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('items', false)
            ->where('ordered', false)
            ->where('groups.0.items.0.name', '#'.$image->id)
            ->where('groups.0.items.0.banner', route('banner.image', $image->file->name))
            ->where('groups.0.items.0.lines', ['60 × 20', 'https://ad.example.test'])
            ->where('groups.0.items.0.marks', [__('Top banner (after login)')]));
        $this->put(self::URL.'/order', ['ids' => [$image->id]])->assertNotFound();
    }

    public function test_an_image_is_required_and_held_to_the_cap_of_the_site(): void
    {
        config(['openpne.images.max_upload_dimension' => 50]);

        $this->post(self::URL, ['name' => 'Promo'])->assertSessionHasErrors('image');
        $this->post(self::URL, ['image' => UploadedFile::fake()->image('a.png', 60, 20)])->assertSessionHasErrors('image');
        $this->post(self::URL, ['image' => UploadedFile::fake()->create('a.svg', 1, 'image/svg+xml')])->assertSessionHasErrors('image');
        config(['openpne.images.max_upload_kilobytes' => 1]);
        $this->post(self::URL, ['image' => UploadedFile::fake()->image('a.png', 32, 32)->size(2)])->assertSessionHasErrors('image');
        $this->assertDatabaseCount('banner_images', 0);
    }

    public function test_the_link_takes_only_what_classic_would_draw_as_a_link(): void
    {
        $image = BannerImage::factory()->create();
        foreach (['ftp://ad.example.test', 'javascript:alert(1)', 'ad.example.test', 'https://ad.example.test/'.str_repeat('a', 65536)] as $url) {
            $this->post(self::URL."/{$image->id}", ['url' => $url])->assertSessionHasErrors('url');
        }
        foreach (['https://ad.example.test', 'mailto:ad@example.test', '/groups/1', null] as $url) {
            $this->post(self::URL."/{$image->id}", ['url' => $url])->assertSessionHasNoErrors();
            $this->assertSame($url, $image->refresh()->url);
        }
    }

    public function test_a_picture_that_cannot_be_read_is_an_error_on_its_field(): void
    {
        $this->mock(StoreBannerImage::class, fn ($mock) => $mock->shouldReceive('__invoke')->once()->andThrow(new ImageProcessingException));

        $this->post(self::URL, ['image' => UploadedFile::fake()->image('a.png')])->assertSessionHasErrors(['image' => ImageProcessingException::userMessage()]);
    }
}
