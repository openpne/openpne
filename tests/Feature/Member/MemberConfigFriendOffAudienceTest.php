<?php

namespace Tests\Feature\Member;

use App\Models\Member;
use App\Models\Profile;
use App\Support\Feature;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class MemberConfigFriendOffAudienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
    }

    public function test_the_forms_show_the_clamped_default_without_a_friends_option(): void
    {
        $this->actingAs($this->memberPreferringFriends());

        $this->get('/member/config?category=diary')
            ->assertOk()
            ->assertSee('<option value="1" selected>', false)
            ->assertDontSee('<option value="2"', false);

        config(['openpne.surface_mode' => 'modern_default']);
        $this->get('/member/config')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.diary.value', (string) Visibility::Members->value)
                ->where('form.diary.options', fn ($options) => collect($options)->pluck('value')->all() === ['1', '3']));
        $this->get('/diary/new')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('diary/new')
                // Members, and it is one of the options on screen, not a hidden substitution.
                ->where('defaultVisibility', (string) Visibility::Members->value)
                ->where('visibilityOptions', fn ($options) => collect($options)->pluck('value')->all() === ['1', '3']));

        // The unit switched on brings the stored choice back.
        $this->setSnsSetting(Feature::Friend->settingKey(), true);
        $this->get('/diary/new')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultVisibility', (string) Visibility::Friends->value));
    }

    public function test_only_a_save_of_the_section_itself_changes_the_stored_preference(): void
    {
        $member = $this->memberPreferringFriends();
        $stored = fn (): ?string => DB::table('member_preferences')->where('member_id', $member->getKey())->where('key', 'diary_default_visibility')->value('value');
        $this->actingAs($member);

        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $this->post('/member/config/surface', ['preferred_surface' => Surface::Modern->value])->assertSessionHasNoErrors();
        $this->post('/member/config/age', ['age_visibility' => (string) Visibility::Members->value])->assertSessionHasNoErrors();
        $this->assertSame((string) Visibility::Friends->value, $stored());

        $this->post('/member/config/diary', ['diary_default_visibility' => (string) Visibility::Friends->value])
            ->assertSessionHasErrors('diary_default_visibility');

        $this->post('/member/config/diary', ['diary_default_visibility' => (string) Visibility::Members->value])->assertSessionHasNoErrors();
        $this->assertSame((string) Visibility::Members->value, $stored());
    }

    private function memberPreferringFriends(): Member
    {
        $member = Member::factory()->create();
        $member->setPreference(PreferenceKey::DiaryDefaultVisibility, Visibility::Friends);

        return $member;
    }
}
