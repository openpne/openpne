<?php

namespace Tests\Feature\Classic;

use App\Models\Diary;
use App\Models\DiaryImage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassicUploadLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_post_forms_state_both_caps_from_the_configuration(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 3072, 'openpne.images.max_upload_kilobytes' => 1536]);
        DB::table('sns_settings')->updateOrInsert(['key' => SnsSettingKey::ImageUploadBrowserShrink->value], ['value' => '0']);
        $hint = __('A file can be up to :size, and a picture up to :image_size.', ['size' => '3 MB', 'image_size' => '1536 KB']);
        $member = Member::factory()->create(['locale' => 'ja']);

        foreach ([route('diary.new'), route('timeline.new')] as $screen) {
            $this->actingAs($member)->get($screen)->assertOk()->assertSee($hint);
        }
    }

    public function test_the_picture_cap_is_not_stated_while_the_browser_shrinks_to_it(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 3072]);

        $this->actingAs(Member::factory()->create(['locale' => 'ja']))->get(route('diary.new'))->assertOk()
            ->assertSee(__('A file can be up to :size.', ['size' => '3 MB']))
            ->assertDontSee(__('A file can be up to :size, and a picture up to :image_size.', ['size' => '3 MB', 'image_size' => '5 MB']));
    }

    public function test_an_edit_form_with_every_slot_taken_states_no_cap(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 3072]);
        $member = Member::factory()->create(['locale' => 'ja']);
        $diary = Diary::factory()->create(['member_id' => $member->getKey()]);
        foreach ([1, 2, 3] as $number) {
            DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'number' => $number]);
        }

        $this->actingAs($member)->get(route('diary.edit', $diary))->assertOk()
            ->assertDontSee(__('A file can be up to :size.', ['size' => '3 MB']));

        $diary->images()->where('number', 2)->delete();
        $this->actingAs($member)->get(route('diary.edit', $diary))->assertOk()
            ->assertSee(__('A file can be up to :size.', ['size' => '3 MB']));
    }

    public function test_the_compose_box_carries_the_file_cap_for_its_script(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 3072]);

        $this->actingAs(Member::factory()->create(['locale' => 'ja']))->get(route('timeline.index'))->assertOk()
            ->assertSee('data-upload-max-bytes="'.(3072 * 1024).'" data-upload-accept="'.e(image_upload_accept()).'" data-upload-too-large="'.e(__('A file can be up to :size.', ['size' => '3 MB'])).'"', false);
    }
}
