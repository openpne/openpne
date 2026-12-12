<?php

namespace Tests\Feature\Classic;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassicUploadLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_post_forms_state_both_caps_from_the_configuration(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 3072, 'openpne.images.max_upload_kilobytes' => 1536]);
        $hint = __('A file can be up to :size, and a picture up to :image_size.', ['size' => '3 MB', 'image_size' => '1536 KB']);
        $member = Member::factory()->create(['locale' => 'ja']);

        foreach ([route('diary.new'), route('timeline.new')] as $screen) {
            $this->actingAs($member)->get($screen)->assertOk()->assertSee($hint);
        }
    }

    public function test_the_compose_box_carries_the_file_cap_for_its_script(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 3072]);

        $this->actingAs(Member::factory()->create(['locale' => 'ja']))->get(route('timeline.index'))->assertOk()
            ->assertSee('data-upload-max-bytes="'.(3072 * 1024).'" data-upload-accept="'.e(image_upload_accept()).'" data-upload-too-large="'.e(__('A file can be up to :size.', ['size' => '3 MB'])).'"', false);
    }
}
