<?php

namespace Tests\Feature\Profile;

use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Services\GadgetService;
use App\Services\SnsSettingService;
use App\Support\PreferenceKey;
use App\Support\Visibility;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassicProfileGadgetTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, string> $config */
    private function makeGadget(string $zone, string $name, array $config = []): Gadget
    {
        $gadget = Gadget::create(['context' => 'profile', 'zone' => $zone, 'name' => $name, 'sort_order' => 0]);
        foreach ($config as $key => $value) {
            GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => $key, 'value' => $value]);
        }
        app(GadgetService::class)->clearCache();

        return $gadget;
    }

    public function test_profile_list_box_gadget_replaces_the_fixed_box(): void
    {
        $owner = Member::factory()->create(['name' => 'Owner']);
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'a-visible-value');
        $this->makeGadget('contents', 'profileListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('class="dparts listBox"', false) // the listBox parts wrapper
            ->assertSee('a-visible-value')
            ->assertDontSee('id="member_profile"', false); // the fixed fallback box is gone
    }

    public function test_member_image_box_counts_the_profile_owner_friends_not_the_viewer(): void
    {
        $owner = Member::factory()->create(['name' => 'Owner']);
        $viewer = Member::factory()->create();
        foreach (Member::factory()->count(2)->create() as $friend) {
            DB::table('friendships')->insert([
                ['member_id' => $owner->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
                ['member_id' => $friend->getKey(), 'friend_id' => $owner->getKey(), 'created_at' => now()],
            ]);
        }
        $this->makeGadget('sideMenu', 'memberImageBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('<p class="text">Owner (2)', false);
    }

    public function test_the_notice_box_stays_in_the_top_slot_when_gadgets_drive_the_page(): void
    {
        $owner = Member::factory()->create();
        // A configured profile gadget switches member/show to the gadget-sections branch;
        // the notice box must still land at the head of #Top ($topPrepend), above Center.
        $this->makeGadget('contents', 'profileListBox');

        $content = (string) $this->actingAs($owner)->get("/member/{$owner->getKey()}")->assertOk()->getContent();

        $top = strpos($content, '<div id="Top">');
        $box = strpos($content, 'id="informationAboutThisIsYourProfilePage"');
        $center = strpos($content, '<div id="Center" role="main">');
        $this->assertNotFalse($top);
        $this->assertNotFalse($box);
        $this->assertNotFalse($center);
        $this->assertGreaterThan($top, $box);
        $this->assertLessThan($center, $box, 'the notice box sits in #Top, above the Center column');
    }

    public function test_profile_list_box_renders_the_nickname_row_with_no_visible_fields(): void
    {
        $owner = Member::factory()->create(['name' => 'Owner']);
        $viewer = Member::factory()->create();
        // No profile fields: OpenPNE 3 still shows the Profile box, seeded with the nickname row.
        $this->makeGadget('contents', 'profileListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('class="dparts listBox"', false) // box renders despite zero visible fields
            ->assertSee('<th>Nickname</th>', false); // the always-present nickname row
    }

    public function test_subject_is_the_profile_owner_not_the_viewer(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $ownerFriend = Member::factory()->create(['name' => 'OwnerFriend']);
        $viewerFriend = Member::factory()->create(['name' => 'ViewerFriend']);
        $this->makeFriends($owner, $ownerFriend);
        $this->makeFriends($viewer, $viewerFriend);
        $this->makeGadget('sideMenu', 'friendListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('OwnerFriend')      // the viewed member's friends
            ->assertDontSee('ViewerFriend'); // not the viewer's
    }

    public function test_guest_sees_public_gadgets_but_not_members_only(): void
    {
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        $ownerFriend = Member::factory()->create(['name' => 'SecretFriend']);
        $this->makeFriends($owner, $ownerFriend);
        $this->webField($owner, 'public-profile-value');
        $this->makeGadget('contents', 'profileListBox'); // viewable by anyone
        $this->makeGadget('sideMenu', 'friendListBox');  // members-only

        $this->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('public-profile-value')
            ->assertDontSee('SecretFriend');
    }

    public function test_active_profile_layout_narrows_the_rendered_zones(): void
    {
        config(['openpne.security.operator_raw_html' => true]);

        DB::table('sns_settings')->insert(['key' => 'gadget_profile_layout', 'value' => 'layoutC']);
        app(SnsSettingService::class)->clearCache();

        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->makeGadget('top', 'freeArea', ['value' => '<p>TopArea</p>']);
        $this->makeGadget('contents', 'freeArea', ['value' => '<p>BodyArea</p>']);

        // layoutC = [contents, bottom]: the top gadget is not rendered.
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('<p>BodyArea</p>', false)
            ->assertDontSee('<p>TopArea</p>', false);
    }

    public function test_profile_layout_letter_tracks_the_setting_even_with_an_empty_top_zone(): void
    {
        DB::table('sns_settings')->insert(['key' => 'gadget_profile_layout', 'value' => 'layoutA']);
        app(SnsSettingService::class)->clearCache();

        // OpenPNE 3 keys the letter off the setting, so a layoutA with only a sideMenu gadget stays A.
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->makeGadget('sideMenu', 'profileListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('id="LayoutA"', false)
            ->assertDontSee('id="LayoutB"', false);
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    public function test_profile_list_box_gadget_shows_the_age_row_after_the_nickname(): void
    {
        $this->travelTo(Carbon::parse('2026-06-24'));
        $owner = Member::factory()->create(['name' => 'Owner']);
        $owner->setPreference(PreferenceKey::AgeVisibility, Visibility::Members);
        $viewer = Member::factory()->create();
        $this->giveBirthday($owner, '1990-06-23');
        $this->makeGadget('contents', 'profileListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSeeInOrder(['<th>Nickname</th>', '<th>Age</th>'], false) // age sits right after nickname
            ->assertSee('36 years old');
    }

    public function test_profile_list_box_gadget_hides_age_from_a_guest(): void
    {
        $this->travelTo(Carbon::parse('2026-06-24'));
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        $owner->setPreference(PreferenceKey::AgeVisibility, Visibility::Open); // even web-public age is hidden
        $this->giveBirthday($owner, '1990-06-23');
        $this->makeGadget('contents', 'profileListBox');

        $this->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('<th>Age</th>', false);
    }

    public function test_gadget_driven_profile_still_offers_the_friend_request_entry(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'v');
        $this->makeGadget('contents', 'profileListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('informationAboutThisIsYourProfilePage')
            ->assertSee("/friend/link?id={$owner->getKey()}");
    }

    public function test_profile_field_value_url_is_auto_linked(): void
    {
        $owner = Member::factory()->create(['name' => 'Owner']);
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'see https://example.com/x');
        $this->makeGadget('contents', 'profileListBox');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('<a href="https://example.com/x" target="_blank" rel="noopener noreferrer nofollow">https://example.com/x<span class="sr-only" data-new-tab-notice="Opens in a new tab"></span></a>', false);
    }

    public function test_nickname_row_is_not_auto_linked(): void
    {
        config(['openpne.security.operator_raw_html' => true]);

        // A nickname is not free-text profile content, so a URL-looking name must not be linkified.
        $owner = Member::factory()->create(['name' => 'https://nick.example/x']);
        $viewer = Member::factory()->create();
        $this->makeGadget('contents', 'profileListBox'); // nickname-only box, no linkified fields

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('<th>Nickname</th>', false)
            ->assertDontSee('rel="noopener noreferrer nofollow"', false); // no auto-link anchor rendered
    }

    private function giveBirthday(Member $owner, string $date): void
    {
        $profile = Profile::factory()->create(['name' => 'op_preset_birthday', 'form_type' => 'date']);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $date, 'value_datetime' => $date.' 00:00:00',
        ]);
    }

    private function fieldFor(Member $owner, Visibility $visibility, string $value): void
    {
        $profile = Profile::factory()->create(['is_edit_public_flag' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $value, 'visibility' => $visibility,
        ]);
    }

    private function webField(Member $owner, string $value): void
    {
        $profile = Profile::factory()->create(['is_edit_public_flag' => true, 'is_public_web' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $value, 'visibility' => Visibility::Open,
        ]);
    }
}
