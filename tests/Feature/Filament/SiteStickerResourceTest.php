<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\SiteStickers\Pages\CreateSiteSticker;
use App\Filament\Resources\SiteStickers\Pages\EditSiteSticker;
use App\Filament\Resources\SiteStickers\Pages\ListSiteStickers;
use App\Models\Group;
use App\Models\Sticker;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ImageBytes;
use Tests\TestCase;

class SiteStickerResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_creates_one_after_the_others_and_replaces_its_picture(): void
    {
        Sticker::factory()->create(['sort_order' => 30]);
        Livewire::test(CreateSiteSticker::class)->fillForm(['name' => ' おにぎり ', 'image' => $this->png()])->call('create')->assertHasNoFormErrors();

        $sticker = Sticker::query()->orderByDesc('id')->first();
        $first = $sticker->file;
        $this->assertSame(['おにぎり', 40, null, 'sticker'], [$sticker->name, $sticker->sort_order, $sticker->group_id, $first->related_entity_type]);
        $this->assertSame(1, DB::table('admin_operations')->where('subject', 'sticker')->count());

        Livewire::test(EditSiteSticker::class, ['record' => $sticker->id])->fillForm(['name' => 'おむすび'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($first->id, $sticker->refresh()->file_id);

        Livewire::test(EditSiteSticker::class, ['record' => $sticker->id])->fillForm(['image' => $this->png()])->call('save')->assertHasNoFormErrors();
        $this->assertNotSame($first->id, $sticker->refresh()->file_id);
        $this->assertModelMissing($first);
    }

    public function test_refuses_no_picture_and_a_name_too_long(): void
    {
        Livewire::test(CreateSiteSticker::class)->fillForm(['name' => str_repeat('あ', 21)])->call('create')->assertHasFormErrors(['name', 'image']);
    }

    public function test_lists_the_sites_own_alone(): void
    {
        $site = Sticker::factory()->create();
        $group = Sticker::factory()->create(['group_id' => Group::factory()->create()->getKey()]);

        Livewire::test(ListSiteStickers::class)
            ->assertCanSeeTableRecords([$site])
            ->assertCanNotSeeTableRecords([$group])
            ->call('updateTableColumnState', 'is_enabled', (string) $site->id, false);
        $this->assertFalse($site->refresh()->is_enabled);
        $this->assertSame(1, DB::table('admin_operations')->where('subject', 'sticker')->count());
    }

    public function test_deletes_one_with_its_file(): void
    {
        $sticker = Sticker::factory()->create();
        $file = $sticker->file;

        Livewire::test(EditSiteSticker::class, ['record' => $sticker->id])->callAction(DeleteAction::class);

        $this->assertModelMissing($sticker);
        $this->assertModelMissing($file);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('a.png', ImageBytes::png(32, 32));
    }
}
