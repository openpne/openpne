<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Stickers\PictureSticker;
use App\Models\File;
use App\Models\Group;
use App\Models\Member;
use App\Models\Sticker;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ImageBytes;

class GroupStickerTest extends TalkTestCase
{
    private Group $talk;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->talk = $this->group();
        $this->url = "/groups/{$this->talk->getKey()}/stickers";
    }

    public function test_an_administrator_registers_renames_switches_off_and_deletes(): void
    {
        $this->actingAs($this->subAdminOf($this->talk));

        $this->post($this->url, ['name' => 'Mascot', 'image' => $this->png()])->assertRedirect($this->url)->assertSessionHasNoErrors();
        $sticker = Sticker::sole();
        $this->assertSame([$this->talk->getKey(), 'sticker', $sticker->getKey()], [$sticker->group_id, $sticker->file->related_entity_type, (int) $sticker->file->related_entity_id]);

        $this->post("{$this->url}/{$sticker->getKey()}", ['name' => 'Our mascot'])->assertRedirect($this->url);
        $this->post("{$this->url}/{$sticker->getKey()}", ['is_enabled' => false])->assertRedirect($this->url);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->component('community/stickers')
            ->where('stickers.0.name', 'Our mascot')
            ->where('stickers.0.isEnabled', false));

        $this->post("{$this->url}/{$sticker->getKey()}/delete")->assertRedirect($this->url);
        $this->assertDatabaseCount('stickers', 0);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_nobody_else_reaches_it(): void
    {
        $sticker = Sticker::factory()->create(['group_id' => $this->talk->getKey()]);

        foreach ([$this->memberOf($this->talk), Member::factory()->create(), $this->adminOf($this->group())] as $other) {
            $this->actingAs($other);
            $this->get($this->url)->assertNotFound();
            $this->post($this->url, ['name' => 'x', 'image' => $this->png()])->assertNotFound();
            $this->post("{$this->url}/{$sticker->getKey()}", ['name' => 'x'])->assertNotFound();
            $this->post("{$this->url}/{$sticker->getKey()}/delete")->assertNotFound();
        }
        $this->assertModelExists($sticker);
    }

    public function test_an_administrator_touches_neither_another_groups_nor_the_sites(): void
    {
        $this->actingAs($this->adminOf($this->talk));

        foreach ([null, $this->group()->getKey()] as $groupId) {
            $sticker = Sticker::factory()->create(['group_id' => $groupId]);
            $this->post("{$this->url}/{$sticker->getKey()}", ['name' => 'x'])->assertNotFound();
            $this->post("{$this->url}/{$sticker->getKey()}/delete")->assertNotFound();
        }
    }

    public function test_refuses_a_bad_name_or_picture_and_one_too_many(): void
    {
        $this->actingAs($this->adminOf($this->talk));

        foreach (['', '　', str_repeat('あ', PictureSticker::MAX_NAME + 1), "a\nb"] as $name) {
            $this->post($this->url, ['name' => $name, 'image' => $this->png()])->assertSessionHasErrors('name');
        }
        $this->post($this->url, ['name' => 'x', 'image' => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])->assertSessionHasErrors('image');

        Sticker::factory()->count(PictureSticker::MAX_PER_GROUP)->create(['group_id' => $this->talk->getKey()]);
        $files = File::count();
        $this->post($this->url, ['name' => 'x', 'image' => $this->png()])->assertSessionHasErrors('image');
        $this->assertSame($files, File::count());
    }

    public function test_there_is_no_screen_with_stickers_switched_off_nor_on_classic(): void
    {
        $this->actingAs($this->adminOf($this->talk));

        $this->setSnsSetting(SnsSettingKey::FeatureStickersEnabled, false);
        $this->get($this->url)->assertNotFound();
        $this->setSnsSetting(SnsSettingKey::FeatureStickersEnabled, true);
        // The board's comments still take them.
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->get($this->url)->assertOk();
        config(['openpne.surface_mode' => 'classic_default']);
        $this->get($this->url)->assertRedirect("/groups/{$this->talk->getKey()}");
    }

    public function test_a_groups_picture_is_seen_by_whoever_may_read_the_group_and_the_sites_by_anyone(): void
    {
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $ours = Sticker::factory()->create(['group_id' => $closed->getKey()])->file->refresh();
        $site = Sticker::factory()->create()->file->refresh();
        [$member, $outsider] = [$this->memberOf($closed), Member::factory()->create()];

        $this->assertTrue(Gate::forUser($member)->allows('view', $ours));
        $this->assertFalse(Gate::forUser($outsider)->allows('view', $ours));
        $this->assertTrue(Gate::forUser($outsider)->allows('view', $site));
        $this->assertFalse(Gate::forUser(null)->allows('view', $ours));
        $this->assertTrue(Gate::forUser(null)->allows('view', $site));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->assertTrue(Gate::forUser($member)->allows('view', $ours));
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->assertFalse(Gate::forUser($member)->allows('view', $ours));
        $this->assertTrue(Gate::forUser($member)->allows('view', $site));
    }

    public function test_deleting_the_group_takes_its_stickers_and_their_files(): void
    {
        $admin = $this->adminOf($this->talk);
        $ours = Sticker::factory()->create(['group_id' => $this->talk->getKey()]);
        $site = Sticker::factory()->create();
        $file = $ours->file;

        app(DeleteGroup::class)($admin, $this->talk);

        $this->assertModelMissing($ours);
        $this->assertModelMissing($file);
        $this->assertModelExists($site->file);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('a.png', ImageBytes::png(32, 32));
    }
}
