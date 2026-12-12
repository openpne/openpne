<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\BannerImages\BannerImageResource;
use App\Filament\Resources\BannerImages\Pages\CreateBannerImage;
use App\Filament\Resources\BannerImages\Pages\EditBannerImage;
use App\Filament\Resources\BannerImages\Pages\ListBannerImages;
use App\Models\BannerImage;
use App\Models\File;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * storeFiles(false) temporary uploads cannot be driven through Livewire's test harness, so the
 * upload/replace/delete behaviour is asserted on the actions directly; this covers the form wiring
 * and validation.
 */
class BannerImageResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_the_create_page_loads(): void
    {
        Livewire::test(CreateBannerImage::class)->assertOk();
    }

    public function test_the_image_field_follows_the_configured_cap(): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 123);

        Livewire::test(CreateBannerImage::class)
            ->assertFormFieldExists('image', checkFieldUsing: fn (FileUpload $field): bool => $field->getMaxSize() === 123);
    }

    public function test_creating_requires_an_image(): void
    {
        Livewire::test(CreateBannerImage::class)
            ->fillForm(['url' => 'https://ad.example.test', 'name' => 'Promo'])
            ->call('create')
            ->assertHasFormErrors(['image']);

        $this->assertSame(0, BannerImage::count());
    }

    public function test_the_link_url_takes_only_what_classic_would_draw_as_a_link(): void
    {
        foreach (['ftp://ad.example.test', 'javascript:alert(1)', 'ad.example.test'] as $url) {
            Livewire::test(CreateBannerImage::class)
                ->fillForm(['url' => $url])
                ->call('create')
                ->assertHasFormErrors(['url']);
        }

        foreach (['https://ad.example.test', 'mailto:ad@example.test', '/groups/1', ''] as $url) {
            Livewire::test(CreateBannerImage::class)
                ->fillForm(['url' => $url])
                ->call('create')
                ->assertHasNoFormErrors(['url']);
        }
    }

    public function test_the_lightbox_is_not_handed_a_link_that_could_run_script(): void
    {
        $image = (new BannerImage)->forceFill(['url' => 'javascript:alert(1)']);
        $image->setRelation('file', (new File)->forceFill(['name' => 'b_token']));

        $this->assertSame('', BannerImageResource::lightboxImageAttributes($image)['data-lb-url']);

        $image->url = 'https://ad.example.test';

        $this->assertSame('https://ad.example.test', BannerImageResource::lightboxImageAttributes($image)['data-lb-url']);
    }

    public function test_the_list_page_loads(): void
    {
        Livewire::test(ListBannerImages::class)->assertOk();
    }

    public function test_the_list_thumbnail_opens_the_lightbox(): void
    {
        // A row present exercises the thumbnail column, which is wired to the shared lightbox on click.
        $image = BannerImage::factory()->create(['name' => 'Promo']);

        Livewire::test(ListBannerImages::class)
            ->assertOk()
            ->assertSee($image->file->name)
            ->assertSee('open-image-lightbox')
            // Data rides on data-* attributes (not a JSON literal that attribute escaping would mangle).
            ->assertSee('data-lb-src');
    }

    public function test_the_edit_page_preview_opens_the_lightbox(): void
    {
        // The current-image preview reads the record and is wired to the shared lightbox on click.
        $image = BannerImage::factory()->create(['name' => 'Promo']);

        Livewire::test(EditBannerImage::class, ['record' => $image->getRouteKey()])
            ->assertOk()
            ->assertSee($image->file->name)
            ->assertSee('open-image-lightbox')
            ->assertSee('data-lb-src');
    }

    public function test_a_link_url_longer_than_its_column_is_an_error(): void
    {
        Livewire::test(CreateBannerImage::class)
            ->fillForm(['url' => 'https://ad.example.test/'.str_repeat('a', 65536)])
            ->call('create')
            ->assertHasFormErrors(['url']);
    }
}
