<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Group;
use App\Models\Sticker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ImageBytes;
use Tests\TestCase;

class SiteStickerItemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_adds_one_after_the_others_and_replaces_its_picture(): void
    {
        Sticker::factory()->create(['sort_order' => 30]);
        $this->post('/admin/site-stickers', ['name' => ' おにぎり ', 'image' => $this->png(), 'is_enabled' => '1'])->assertSessionHasNoErrors();

        $sticker = Sticker::query()->orderByDesc('id')->first();
        $first = $sticker->file;
        $this->assertSame(['おにぎり', 40, null, 'sticker'], [$sticker->name, $sticker->sort_order, $sticker->group_id, $first->related_entity_type]);
        $this->assertSame(1, DB::table('admin_operations')->where('subject', 'sticker')->count());

        $this->post("/admin/site-stickers/{$sticker->id}", ['name' => 'おむすび'])->assertSessionHasNoErrors();
        $this->assertSame([$first->id, 'おむすび'], [$sticker->refresh()->file_id, $sticker->name]);

        $this->post("/admin/site-stickers/{$sticker->id}", ['image' => $this->png()])->assertSessionHasNoErrors();
        $this->assertNotSame($first->id, $sticker->refresh()->file_id);
        $this->assertModelMissing($first);
    }

    public function test_refuses_no_picture_what_is_none_and_a_name_too_long(): void
    {
        $this->post('/admin/site-stickers', ['name' => str_repeat('あ', 21)])->assertSessionHasErrors(['name', 'image']);
        $this->post('/admin/site-stickers', ['name' => 'a', 'image' => 'x'])->assertSessionHasErrors('image');
        $this->post('/admin/site-stickers', ['name' => 'a', 'image' => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])->assertSessionHasErrors('image');
        $this->assertDatabaseCount('files', 0);
    }

    public function test_reaches_the_sites_own_alone(): void
    {
        $site = Sticker::factory()->create();
        $group = Sticker::factory()->create(['group_id' => Group::factory()->create()->getKey(), 'sort_order' => 1]);

        $this->get('/admin/site-stickers')->assertInertia(fn (AssertableInertia $page) => $page->has('groups.0.items', 1)->where('groups.0.items.0.id', $site->id));
        $this->get("/admin/site-stickers/{$group->id}/edit")->assertNotFound();
        $this->post("/admin/site-stickers/{$group->id}", ['name' => 'x'])->assertNotFound();
        $this->put("/admin/site-stickers/{$group->id}/enabled", ['enabled' => false])->assertNotFound();
        $this->delete("/admin/site-stickers/{$group->id}");
        $this->put('/admin/site-stickers/order', ['ids' => [$group->id, $site->id]]);
        $this->assertSame([true, 1], [$group->refresh()->is_enabled, $group->sort_order]);

        $this->put("/admin/site-stickers/{$site->id}/enabled", ['enabled' => false])->assertRedirect();
        $this->assertFalse($site->refresh()->is_enabled);
    }

    public function test_deletes_one_with_its_file(): void
    {
        $sticker = Sticker::factory()->create();
        $file = $sticker->file;

        $this->delete("/admin/site-stickers/{$sticker->id}")->assertRedirect();

        $this->assertModelMissing($sticker);
        $this->assertModelMissing($file);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('a.png', ImageBytes::png(32, 32));
    }
}
