<?php

namespace Tests\Feature\Diary\Classic;

use App\Features\Diary\Actions\CreateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Models\Diary;
use App\Models\DiaryImage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Locks the new/edit form elements openpne:screen-parity marks Ported, which the inventory leans on. */
class DiaryFormParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_form_offers_the_members_friends_private_visibility_choices(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/diary/new')
            ->assertOk()
            ->assertSee('name="visibility"', false) // the Ported visibility choice
            ->assertSee('All members')              // Visibility::Members
            ->assertSee('Owner only');              // Visibility::Private
    }

    public function test_new_form_offers_web_public_when_the_gate_is_enabled(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/diary/new')
            ->assertOk()
            ->assertSee('Anyone on the web'); // Visibility::Open->label(), default-on gate
    }

    public function test_new_form_hides_web_public_when_the_gate_is_disabled(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/diary/new')
            ->assertOk()
            ->assertDontSee('Anyone on the web');
    }

    public function test_edit_form_preselects_the_diary_visibility(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey(), 'visibility' => Visibility::Private]);

        $this->actingAs($owner)->get("/diary/edit/{$diary->getKey()}")
            ->assertOk()
            ->assertSee('id="diary_public_flag_3" class="input_radio" checked', false); // Private preselected
    }

    public function test_the_visibility_radios_carry_the_public_flag_ids_in_the_order_openpne3_listed_them(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->get('/diary/new');

        $response->assertOk();
        $response->assertSeeInOrder([
            '<ul class="radio_list">',
            '<input type="radio" name="visibility" value="0" id="diary_public_flag_4" class="input_radio"',
            '<label for="diary_public_flag_4">Anyone on the web</label>',
            'id="diary_public_flag_1" class="input_radio" checked',
            'id="diary_public_flag_2" class="input_radio"',
            'id="diary_public_flag_3" class="input_radio"',
        ], false);
        $response->assertDontSee('<select', false);
    }

    public function test_the_form_marks_body_and_visibility_required_but_not_the_title_and_prints_the_notice(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->get('/diary/new');

        $response->assertOk();
        $response->assertSee('<strong>*</strong> is required field.', false);
        $response->assertSee('<label for="diary_title">Title</label>', false);
        $response->assertSee('<label for="diary_body">Body <strong>*</strong>', false);
        $response->assertSee('<label>Visibility <strong>*</strong>', false);
    }

    public function test_the_create_form_has_one_labelled_photo_row_per_slot(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->get('/diary/new');

        $response->assertOk();
        foreach ([1, 2, 3] as $n) {
            $response->assertSeeInOrder([
                '<label for="diary_photo_'.$n.'_photo">Attachment '.$n.'</label>',
                '<ul id="diary_photo_'.$n.'">',
                '<input type="file" name="images[]" id="diary_photo_'.$n.'_photo"',
            ], false);
        }
        $response->assertDontSee('name="remove_images[]"', false);
    }

    public function test_the_edit_form_shows_an_occupied_slot_as_its_photo_and_remove_checkbox(): void
    {
        $owner = Member::factory()->create();
        $diary = app(CreateDiary::class)($owner, new DiaryFormData(title: 'T', body: 'B', visibility: Visibility::Members), [UploadedFile::fake()->image('i.png', 20, 20)]);
        $image = $diary->images()->with('file')->first();

        $response = $this->actingAs($owner)->get("/diary/edit/{$diary->getKey()}");

        $response->assertOk();
        $response->assertSeeInOrder([
            '<ul id="diary_photo_1">',
            $image->file->thumbnailUrl(120, 120, square: true),
            '<input type="checkbox" name="remove_images[]" value="'.$image->id.'" id="diary_photo_1_photo"',
            '<ul id="diary_photo_2">',
            '<input type="file" name="images[]" id="diary_photo_2_photo"',
            '<ul id="diary_photo_3">',
            '<input type="file" name="images[]" id="diary_photo_3_photo"',
        ], false);
        $this->assertSame(2, substr_count((string) $response->getContent(), 'name="images[]"'));
    }

    public function test_an_image_outside_the_slots_or_sharing_one_keeps_a_remove_only_row(): void
    {
        // Upgraded diaries keep OpenPNE 3's numbers, which a site could raise above three, and (diary, number) is not unique here.
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey()]);
        $fifth = DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'number' => 5]);
        [$first, $twin] = [
            DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'number' => 1]),
            DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'number' => 1]),
        ];

        $response = $this->actingAs($owner)->get("/diary/edit/{$diary->getKey()}");

        $response->assertOk();
        $content = (string) $response->getContent();
        foreach ([$fifth, $first, $twin] as $image) {
            $this->assertStringContainsString('name="remove_images[]" value="'.$image->id.'"', $content);
        }
        $this->assertSame(3, substr_count($content, 'name="remove_images[]"'));
        $this->assertSame(2, substr_count($content, 'name="images[]"'));
        $this->assertSame(1, substr_count($content, 'id="diary_photo_1_photo"'));
        $response->assertSeeInOrder(['<ul id="diary_photo_3">', '<label>Attachment 5</label>'], false);
        $response->assertSeeInOrder(['<ul id="diary_photo_3">', '<label>Attachment 1</label>'], false);
    }

    public function test_the_comment_form_names_its_box_and_photo_rows_as_openpne3_did(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey(), 'visibility' => Visibility::Members]);

        $response = $this->actingAs($owner)->get("/diary/{$diary->getKey()}");

        $response->assertOk();
        $response->assertSeeInOrder([
            '<strong>*</strong> is required field.',
            '<label for="diary_comment_body">Comment <strong>*</strong>',
            '<textarea id="diary_comment_body" name="body" rows="8" cols="40"',
            '<ul id="diary_comment_photo_1">',
            '<input type="file" name="images[]" id="diary_comment_photo_1_photo"',
            '<ul id="diary_comment_photo_2">',
            '<ul id="diary_comment_photo_3">',
            '<input type="submit" class="input_submit" value="Post">',
        ], false);
    }

    /** OpenPNE 3 diary/_form.php sets rows 10 / cols 50 on the body widget. */
    public function test_the_body_textarea_keeps_the_size_openpne3_gave_it(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey()]);

        foreach (['/diary/new', "/diary/edit/{$diary->getKey()}"] as $url) {
            $this->actingAs($owner)->get($url)->assertOk()
                ->assertSee('<textarea id="diary_body" name="body" rows="10" cols="50"', false);
        }
    }
}
