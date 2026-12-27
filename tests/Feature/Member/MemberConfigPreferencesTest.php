<?php

namespace Tests\Feature\Member;

use App\Features\Profile\ProfileVisibilityPolicy;
use App\Models\Member;
use App\Models\Profile;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use App\Support\SurfaceMode;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class MemberConfigPreferencesTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    public function test_a_choice_is_stored_and_answered_where_it_was_made(): void
    {
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);

        foreach (['diary' => ['diary', 'diary_default_visibility'], 'age' => ['publicFlag', 'age_visibility']] as $path => [$category, $key]) {
            config(['openpne.surface_mode' => 'classic_default']);
            $member = Member::factory()->create();
            $page = route('member.config', ['category' => $category]);

            // The form posts to a route without the category, so the page it came from carries it back.
            $this->actingAs($member)->from($page)->post('/member/config/'.$path, [$key => '99'])
                ->assertRedirect($page)
                ->assertSessionHasErrors($key);
            $this->assertDatabaseMissing('member_preferences', ['member_id' => $member->id, 'key' => $key]);

            // Classic says it in the page flash, having nothing beside the control.
            $this->from('/dashboard')->post('/member/config/'.$path, [$key => (string) Visibility::Friends->value])
                ->assertRedirect($page)
                ->assertSessionHas('status');
            $this->assertDatabaseHas('member_preferences', ['member_id' => $member->id, 'key' => $key, 'value' => '2']);
        }
    }

    public function test_a_modern_save_goes_back_to_the_single_page_without_a_flash(): void
    {
        // Modern says it beside the control, so a flash would say one save twice.
        config(['openpne.surface_mode' => 'modern_default']);

        $this->actingAs(Member::factory()->create())->post('/member/config/diary', [
            'diary_default_visibility' => (string) Visibility::Friends->value,
        ])->assertRedirect(route('member.config'))->assertSessionMissing('status');
    }

    public function test_a_crafted_age_post_without_a_birthday_item_persists_nothing(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/age', ['age_visibility' => '99'])->assertSessionHasErrors('age_visibility');
        $this->actingAs($member)->post('/member/config/age', [
            'age_visibility' => (string) Visibility::Friends->value,
        ])->assertRedirect(route('member.config'));

        $this->assertDatabaseMissing('member_preferences', [
            'member_id' => $member->id, 'key' => 'age_visibility',
        ]);
    }

    public function test_an_age_is_opened_to_the_web_only_while_the_site_allows_it_or_where_it_already_is(): void
    {
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $open = ['age_visibility' => (string) Visibility::Open->value];
        // From an empty session, as the form refills itself with what was refused.
        $select = fn (Member $member): string => $this->ageSelect($this->flushSession()->actingAs($member)->get('/member/config?category=publicFlag')->assertOk()->getContent());

        // Off by default. Whoever never chose, or left it, cannot take it.
        $unset = Member::factory()->create();
        $this->actingAs($unset)->post('/member/config/age', $open)->assertSessionHasErrors('age_visibility');
        $this->assertDatabaseMissing('member_preferences', ['member_id' => $unset->id, 'key' => 'age_visibility']);

        $left = Member::factory()->create();
        $left->setPreference(PreferenceKey::AgeVisibility, Visibility::Members);
        $this->assertStringContainsString('<option value="1" selected>', $select($left));
        $this->assertStringNotContainsString('<option value="0"', $select($left));
        $this->actingAs($left)->post('/member/config/age', $open)->assertSessionHasErrors('age_visibility');
        $this->assertDatabaseHas('member_preferences', ['member_id' => $left->id, 'key' => 'age_visibility', 'value' => '1']);

        // Whoever has it stored sees it and can save the form as it stands.
        $stored = Member::factory()->create();
        $stored->setPreference(PreferenceKey::AgeVisibility, Visibility::Open);
        $this->assertStringContainsString('<option value="0" selected>Anyone on the web (currently hidden by a site setting)</option>', $select($stored));
        $this->assertStringNotContainsString('<option value="1" selected>', $select($stored));
        $this->actingAs($stored)->post('/member/config/age', $open)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('member_preferences', ['member_id' => $stored->id, 'key' => 'age_visibility', 'value' => '0']);

        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true);
        $this->actingAs($unset)->post('/member/config/age', $open)->assertSessionHasNoErrors()->assertRedirect(route('member.config', ['category' => 'publicFlag']));
        $this->assertDatabaseHas('member_preferences', ['member_id' => $unset->id, 'key' => 'age_visibility', 'value' => '0']);
    }

    public function test_the_age_category_is_hidden_without_a_birthday_profile_item(): void
    {
        // No birthday item → no age to gate, and no profile-page choice either, so the category is
        // dead weight: absent from the nav and its URL folds into the landing (deliberate divergence
        // from OpenPNE 3's always-on).
        $this->setSnsSetting(SnsSettingKey::ProfileVisibilityPolicy, ProfileVisibilityPolicy::Members);
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config?category=publicFlag')
            ->assertOk()
            ->assertSee('Please select the item')
            ->assertDontSee('id="publicFlagForm"', false)
            ->assertDontSee('href="'.route('member.config', ['category' => 'publicFlag']).'"', false);
    }

    public function test_a_durable_surface_choice_drives_every_feature_and_touches_nothing_else(): void
    {
        // Web-public off: DiaryVisibility::defaultFor() clamps a stored Open to Members at read time,
        // but the stored row must stay Open: a surface change must not write the clamped value back.
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);
        $member = Member::factory()->create();
        $member->setPreference(PreferenceKey::DiaryDefaultVisibility, Visibility::Open);

        // Default surface is Classic; choosing Modern flips a canonical feature route to Modern.
        $this->actingAs($member)->post('/member/config/surface', ['preferred_surface' => 'modern']);
        $this->assertDatabaseHas('member_preferences', ['member_id' => $member->id, 'key' => 'preferred_surface', 'value' => 'modern']);
        $this->assertDatabaseHas('member_preferences', ['member_id' => $member->id, 'key' => 'diary_default_visibility', 'value' => '0']);
        $this->get('/friend/list')->assertInertia(fn (Assert $page) => $page->component('friend/list'));

        // Switching to Classic flips it back, and lands on the Classic category page rather than on
        // a Modern render: the just-written preference resolves the surface of the redirect target.
        $this->post('/member/config/surface', ['preferred_surface' => 'classic'])
            ->assertRedirect(route('member.config', ['category' => 'general']));
        $this->assertDatabaseHas('member_preferences', ['member_id' => $member->id, 'key' => 'preferred_surface', 'value' => 'classic']);
        $this->get('/friend/list')->assertOk()->assertSee('id="page_friend_list"', false);
    }

    public function test_modern_only_hides_the_surface_picker_and_rejects_a_posted_choice(): void
    {
        // Both halves: the picker is not served, and a crafted POST is still rejected.
        config(['openpne.surface_mode' => 'modern_only']);
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('form.surface'));

        $this->actingAs($member)->post('/member/config/surface', ['preferred_surface' => 'classic'])
            ->assertForbidden();

        $this->assertDatabaseMissing('member_preferences', [
            'member_id' => $member->id, 'key' => 'preferred_surface',
        ]);
    }

    public function test_classic_only_hides_the_general_category_and_rejects_a_posted_choice(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $member = Member::factory()->create();

        // Neither the nav link nor the form at its URL: the category folds into the landing.
        $this->actingAs($member)->get('/member/config?category=general')
            ->assertOk()
            ->assertDontSee('href="'.route('member.config', ['category' => 'general']).'"', false)
            ->assertDontSee('id="generalForm"', false)
            ->assertSee('Please select the item');

        $this->actingAs($member)->post('/member/config/surface', ['preferred_surface' => 'modern'])
            ->assertForbidden();

        $this->assertDatabaseMissing('member_preferences', [
            'member_id' => $member->id, 'key' => 'preferred_surface',
        ]);
    }

    public function test_saving_the_current_surface_is_a_no_op_so_an_unset_member_stays_unset(): void
    {
        // The default is Modern here, so an unset member saving Modern stays unset and keeps
        // following it.
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/surface', ['preferred_surface' => 'modern']);

        $this->assertDatabaseMissing('member_preferences', [
            'member_id' => $member->id, 'key' => 'preferred_surface',
        ]);
        $this->actingAs($member)->get('/friend/list')
            ->assertInertia(fn (Assert $page) => $page->component('friend/list'));
    }

    public function test_a_picker_left_open_across_a_default_change_is_read_as_it_was_shown(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault);
        [$keeping, $choosing] = Member::factory()->count(2)->create()->all();
        // Another than the shown one is a choice.
        $this->actingAs($choosing)->post('/member/config/surface', ['preferred_surface' => 'modern', 'shown_surface' => 'classic']);
        $this->assertDatabaseHas('member_preferences', ['member_id' => $choosing->id, 'key' => 'preferred_surface', 'value' => 'modern']);

        $this->actingAs($keeping)->get(route('member.config', ['category' => 'general']))
            ->assertSee('<input type="hidden" name="shown_surface" value="classic">', false);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernDefault);

        // What was shown, saved as it was, is none, whatever the default is by now.
        $this->post('/member/config/surface', ['preferred_surface' => 'classic', 'shown_surface' => 'classic']);
        $this->assertDatabaseMissing('member_preferences', ['member_id' => $keeping->id, 'key' => 'preferred_surface']);
    }

    public function test_the_language_form_returns_to_the_language_category(): void
    {
        // Language posts to the shared locale.switch, which redirects to url()->previous(); from the
        // language category page that preserves ?category=language.
        $member = Member::factory()->create();

        $this->actingAs($member)
            ->from(route('member.config', ['category' => 'language']))
            ->post(route('locale.switch'), ['locale' => 'en'])
            ->assertRedirect(route('member.config', ['category' => 'language']));
    }

    private function ageSelect(string $html): string
    {
        $this->assertSame(1, preg_match('~<select id="age_visibility".*?</select>~s', $html, $m));

        return $m[0];
    }
}
